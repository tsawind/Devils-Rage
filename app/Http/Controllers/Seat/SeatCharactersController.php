<?php

declare(strict_types=1);

namespace App\Http\Controllers\Seat;

use App\Http\Controllers\Controller;
use App\Models\Character;
use App\Models\EsiToken;
use App\Support\SharedScopes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Session;

/**
 * Patch 49: SeAT's "My accounts" page shows whether each character is logged in to the mapper,
 * and its "add to the mapper" button comes here and goes straight back to SeAT afterwards.
 */
final class SeatCharactersController extends Controller
{
    /** At most this many characters per question (a director has a few dozen). */
    private const int MAX_IDS = 300;

    /**
     * @param  array<string, string>  $extra
     */
    public static function withQuery(string $url, array $extra): string
    {
        [$address, $anchor] = array_pad(explode('#', $url, 2), 2, null);

        return $address.(str_contains($address, '?') ? '&' : '?').http_build_query($extra).($anchor === null ? '' : '#'.$anchor);
    }

    /**
     * Which of these characters the mapper has a working login for. Asked by SeAT only
     * (the shared bot key in X-DR-Key); answers yes/no per id, nothing else.
     */
    public function index(Request $request): JsonResponse
    {
        $key = (string) config('services.seat_bot.key');
        abort_if(mb_strlen($key) < 32, 404);
        abort_unless(hash_equals($key, (string) $request->header('X-DR-Key', '')), 401);

        $ids = collect(explode(',', (string) $request->query('ids', '')))
            ->map(fn (string $id): int => (int) mb_trim($id))
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->take(self::MAX_IDS)
            ->values();

        $tokens = EsiToken::query()
            ->whereIn('character_id', $ids)
            ->with('esiScopes')
            ->get(['id', 'character_id', 'refresh_token']);
        // 30 Nov: a working login has every permission the mapper asks for now (structures,
        // fatigue… were added later), so "Mapper ✓" turns into "Mapper add" until it's renewed.
        $wanted = \App\Models\EsiScope::query()->where('is_default', true)->pluck('name')->all();
        $loggedIn = $tokens
            ->filter(fn (EsiToken $token): bool => $token->refresh_token !== null && array_diff($wanted, $token->esiScopes->pluck('name')->all()) === [])
            ->pluck('character_id')->map(fn ($id): int => (int) $id)->flip();
        $known = $tokens->pluck('character_id')->map(fn ($id): int => (int) $id)->flip();
        $chatLogOff = Character::query()->whereIn('id', $ids)->where('chat_log_to_file', false)->pluck('id')->map(fn ($id): int => (int) $id)->values();

        // 30 Dec: what a login lacks, so SeAT can tell whether an ally's has all it chose to share.
        $missing = $tokens->filter(fn (EsiToken $token): bool => $token->refresh_token !== null)
            ->groupBy('character_id')
            ->map(fn ($own): array => $own->map(fn (EsiToken $token): array => array_values(array_diff($wanted, $token->esiScopes->pluck('name')->all())))->sortBy(fn (array $lacks): int => count($lacks))->first() ?? []);

        return response()->json([
            // A working login (location tracking and the rest).
            'characters' => $ids->mapWithKeys(fn (int $id): array => [(string) $id => $loggedIn->has($id)])->all(),
            // Patch 49b: logged in at all (a public-only character has no tracking login).
            'known' => $ids->mapWithKeys(fn (int $id): array => [(string) $id => $known->has($id)])->all(),
            'missing' => (object) $missing->all(),
            // Patch 54: characters the desktop app last saw with EVE's "Log Chat to File" off.
            'chat_log_off' => $chatLogOff->all(),
        ]);
    }

    /**
     * Add a character to your mapper login, then go back to the SeAT page you came from.
     * Only addresses on our SeAT are taken as the way back.
     *
     * 30 Dec: SeAT's login comes straight here, so one go covers both. `share`: only these groups
     * of permissions (an ally's); `character`: who just logged in to SeAT, to notice another one
     * being picked here; `known`: the mapper knows this pilot already.
     */
    public function create(Request $request): RedirectResponse
    {
        $return = (string) $request->query('return', '');
        if ($this->isSeatAddress($return)) {
            Session::put('redirect_to', $return);
        }
        if (! $request->user()) {
            if (! $this->isSeatAddress($return)) {
                return to_route('login');
            }
            // Signed out here, but the mapper knows this pilot: another login now would make a
            // second mapper account for an alt. A new pilot's first character makes theirs.
            if ($request->boolean('known')) {
                Session::forget('redirect_to');

                return redirect()->away(self::withQuery($return, ['mapper' => 'signed-out']));
            }
        }
        $share = $request->filled('share') ? array_values(array_filter(explode(',', (string) $request->query('share')))) : null;
        // For the very next step only: another EVE login started later isn't held to it.
        Session::flash('seat_login_start', ['character' => $request->integer('character') ?: null, 'scopes' => $share === null ? null : SharedScopes::for($share)]);

        // Patch 49b: a public-only character asks EVE for no permissions.
        $query = ($request->user() ? ['add_to_account' => 1] : []) + ($request->boolean('public') ? ['without_scopes' => 1] : []);

        return to_route('eve.show', $query);
    }

    /**
     * 30 Dec: a character was set to Public on SeAT (name, corp and alliance only): the mapper
     * drops its EVE logins, so it isn't tracked any more. It stays on its pilot's account.
     */
    public function forget(Request $request): JsonResponse
    {
        $key = (string) config('services.seat_bot.key');
        abort_if(mb_strlen($key) < 32, 404);
        abort_unless(hash_equals($key, (string) $request->header('X-DR-Key', '')), 401);

        $forgotten = 0;
        EsiToken::query()->where('character_id', $request->integer('character'))->get()->each(function (EsiToken $token) use (&$forgotten): void {
            $token->esiScopes()->detach();
            $token->delete();
            $forgotten++;
        });

        return response()->json(['forgotten' => $forgotten]);
    }

    private function isSeatAddress(string $url): bool
    {
        $seatHost = parse_url((string) config('services.seat_bot.url'), PHP_URL_HOST);
        $parts = parse_url($url);

        return is_string($seatHost) && $seatHost !== ''
            && is_array($parts)
            && ($parts['scheme'] ?? '') === 'https'
            && mb_strtolower($parts['host'] ?? '') === mb_strtolower($seatHost)
            && ! isset($parts['user'], $parts['pass']);
    }
}
