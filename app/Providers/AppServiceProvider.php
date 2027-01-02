<?php

declare(strict_types=1);

namespace App\Providers;

use App\DTO\CTA;
use App\Models\ServerStatus;
use App\Policies\PersonalAccessTokenPolicy;
use App\Services\EsiNameResolver;
use App\Services\NameResolver;
use App\Support\Broadcasting\SteadyBroadcaster;
use App\Support\EveLoginOutage;
use App\Support\SqliteFunctions;
use Carbon\CarbonImmutable;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Knuckles\Scribe\Scribe;
use Laravel\Sanctum\PersonalAccessToken;
use SocialiteProviders\Discord\Provider as DiscordProvider;
use SocialiteProviders\Eveonline\Provider;
use SocialiteProviders\Manager\SocialiteWasCalled;

use function Laravel\Prompts\info;

final class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(NameResolver::class, EsiNameResolver::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        JsonResource::withoutWrapping();

        $this->registerNotificationMacro();

        Model::shouldBeStrict();
        Model::unguard();
        Model::automaticallyEagerLoadRelationships();

        Vite::useAggressivePrefetching();

        $this->ensureStorageLink();

        Event::listen(ConnectionEstablished::class, SqliteFunctions::add(...));

        // 1 Jan: a change is never lost to the live-update server being away.
        Broadcast::extend('reverb', fn (Application $app, array $config): SteadyBroadcaster => new SteadyBroadcaster($app->make(BroadcastManager::class)->pusher($config)));

        if (! app()->environment(['local', 'testing']) && ! config('local.enabled')) {
            URL::forceHttps();
        }

        Date::use(CarbonImmutable::class);

        Event::listen(function (SocialiteWasCalled $event): void {
            $event->extendSocialite('eveonline', Provider::class);
            $event->extendSocialite('discord', DiscordProvider::class);
        });

        // 1 Jan: an EVE login outage must not log pilots out of the mapper.
        Event::listen(ResponseReceived::class, fn (ResponseReceived $event) => EveLoginOutage::heard($event));

        Gate::policy(PersonalAccessToken::class, PersonalAccessTokenPolicy::class);

        // Patch 39: a share-link viewer who isn't logged in can still follow the map live: the
        // "map-share" guard (broadcasting only) stands for whoever holds a share link in their session.
        Auth::viaRequest('map-share', fn (Request $request): ?GenericUser => self::shareViewer($request));

        $this->reloads('app:restart-killmail-listener', 'killmails');
        $this->reloads('discord:restart', 'discord');

        $this->registerScheduleMacros();
        $this->keepApiDocsDomainAgnostic();
    }

    /**
     * Scribe bakes the generating machine's URL and app name into the docs, so
     * swap them back out for the Blade placeholders they are rendered through.
     */
    private function keepApiDocsDomainAgnostic(): void
    {
        Scribe::afterGenerating(function (array $paths): void {
            $blade = $paths['blade'] ?? null;
            $url = mb_rtrim((string) config('app.url'), '/');

            if ($url === '' || ! is_string($blade) || ! file_exists($blade)) {
                return;
            }

            file_put_contents($blade, str_replace(
                [$url, config('app.name').' API Documentation'],
                ['{{ config("app.url") }}', '{{ config("app.name") }} API Documentation'],
                (string) file_get_contents($blade),
            ));
        });
    }

    private function registerNotificationMacro(): void
    {
        RedirectResponse::macro('notify', function (string $title, string $message = '', string $type = 'success', ?CTA $action = null): RedirectResponse {
            if (request()->boolean('silent')) {
                return $this;
            }

            $notification = [
                'id' => (string) Str::uuid(),
                'title' => $title,
                'message' => $message,
                'type' => $type,
            ];

            if ($action instanceof CTA) {
                $notification['action'] = $action->toArray();
            }

            return $this->with('notification', $notification);
        });
    }

    private function registerScheduleMacros(): void
    {
        ScheduledEvent::macro('notDuringDowntime', fn () => $this->skip(
            function (): bool {
                $status = ServerStatus::query()->latest()->first();

                $should_skip = $status !== null && $status->players === 0;

                if ($should_skip) {
                    info('Skipping scheduled task during downtime (0 players online)');

                    return true;
                }

                return false;
            }
        ));
    }

    /**
     * Devil's Rage: uploads (the map background) live in the storage volume, which
     * survives rebuilds, but the public/storage link lives in the image and is lost
     * on every rebuild. Recreate it on boot so `storage:link` isn't needed by hand.
     */
    private function ensureStorageLink(): void
    {
        $link = public_path('storage');
        if (is_link($link) || file_exists($link)) {
            return;
        }

        try {
            @symlink(storage_path('app/public'), $link);
        } catch (\Throwable) {
            // Not fatal: `php artisan storage:link` still works by hand.
        }
    }

    /**
     * Patch 39: the share-link viewer of this request (session holds a share token), or null.
     */
    public static function shareViewer(Request $request): ?GenericUser
    {
        if (! $request->hasSession()) {
            return null;
        }
        $tokens = collect($request->session()->all())
            ->filter(fn (mixed $value, string $key): bool => str_starts_with($key, 'map_share_token_') && is_string($value) && $value !== '');

        return $tokens->isEmpty() ? null : new GenericUser(['id' => 0, 'name' => 'Share-link viewer']);
    }
}
