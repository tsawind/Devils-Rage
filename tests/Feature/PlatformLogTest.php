<?php

declare(strict_types=1);

use App\Enums\Permission;
use App\Models\Character;
use App\Models\Map;
use App\Models\MapAccess;
use App\Models\PlatformSession;
use App\Models\User;
use App\Services\Presence\PlatformLog;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travel;

/**
 * 24 Dec: who is on the app and who is in a browser, and for how long (app admins only).
 */
function platformPilot(Map $map, string $name): User
{
    $user = User::factory()
        ->has(Character::factory(['name' => $name])->has(MapAccess::factory(['permission' => Permission::Member])->for($map)))
        ->create();
    $user->update(['preferred_character_id' => $user->characters()->value('id')]);

    return $user->fresh();
}

beforeEach(fn () => Cache::flush());

it('logs the map check-ins as sessions per platform', function () {
    $map = Map::factory()->create();
    $pilot = platformPilot($map, 'WickedWrench');

    actingAs($pilot)->postJson(route('maps.presence.store', $map), ['platform' => 'app', 'app_version' => '0.1.9-dev.431'])->assertOk();
    travel(45)->seconds();
    actingAs($pilot)->postJson(route('maps.presence.store', $map), ['platform' => 'app', 'app_version' => '0.1.9-dev.431'])->assertOk();

    $session = PlatformSession::query()->sole();
    expect($session->platform)->toBe('app')
        ->and($session->app_version)->toBe('0.1.9-dev.431')
        ->and($session->name)->toBe('WickedWrench')
        ->and($session->last_seen_at->getTimestamp() - $session->started_at->getTimestamp())->toBeGreaterThanOrEqual(45);

    // A browser at the same time is its own session; no platform given counts as a browser.
    actingAs($pilot)->postJson(route('maps.presence.store', $map))->assertOk();
    expect(PlatformSession::query()->where('platform', 'browser')->count())->toBe(1);

    // A gap over 3 minutes starts a new one.
    travel(10)->minutes();
    actingAs($pilot)->postJson(route('maps.presence.store', $map), ['platform' => 'app', 'app_version' => '0.1.9-dev.431'])->assertOk();
    expect(PlatformSession::query()->where('platform', 'app')->count())->toBe(2);
});

it('adds up time per pilot and shows who is on now', function () {
    $map = Map::factory()->create();
    $pilot = platformPilot($map, 'Tsawind');
    $log = app(PlatformLog::class);

    $log->checkIn($pilot, 'app', '0.1.9-dev.431', 'Tsawind');
    travel(30)->minutes();
    $log->checkIn($pilot, 'app', '0.1.9-dev.431', 'Tsawind');
    travel(1)->minutes();
    $log->checkIn($pilot, 'app', '0.1.9-dev.431', 'Tsawind');

    $summary = $log->summary();
    expect($summary['people'])->toHaveCount(1)
        ->and($summary['people'][0]['name'])->toBe('Tsawind')
        ->and($summary['people'][0]['online'])->toBe(['app'])
        ->and($summary['people'][0]['week']['browser'])->toBe(0)
        ->and($summary['people'][0]['version'])->toBe('0.1.9-dev.431');
    // 30 minutes broke the session (gap over 3), so 1 minute of the second one counts.
    expect($summary['people'][0]['week']['app'])->toBe(60);
});

it('shows the log on the app admin page only', function () {
    $user = User::factory()->create();
    $character = Character::factory()->create(['user_id' => $user->id]);
    config(['access.app_admin_character_ids' => [$character->id]]);
    app(PlatformLog::class)->checkIn($user, 'browser', null, 'Someone');

    actingAs($user)->get(route('app.admin.edit'))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page->has('platforms.people', 1)->where('platforms.people.0.name', 'Someone'));
});
