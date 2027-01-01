<?php

declare(strict_types=1);

use App\Enums\Permission;
use App\Models\Character;
use App\Models\Map;
use App\Models\MapAccess;
use App\Models\MapCamera;
use App\Models\MapCameraEvent;
use App\Models\MapConnection;
use App\Models\MapSolarsystem;
use App\Models\MapVisitor;
use App\Models\User;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;
use function Pest\Laravel\patchJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

/**
 * 29 Dec: a ship that isn't ours is followed from scan to scan, and the cameras on the holes say
 * whether it can have left.
 */
beforeEach(function (): void {
    $now = now();
    DB::table('categories')->insertOrIgnore([['id' => 6, 'name' => 'Ship', 'created_at' => $now, 'updated_at' => $now]]);
    DB::table('groups')->insertOrIgnore([['id' => 1283, 'name' => 'Expedition Frigate', 'category_id' => 6, 'created_at' => $now, 'updated_at' => $now]]);
    DB::table('types')->insertOrIgnore([['id' => 33697, 'name' => 'Prospect', 'group_id' => 1283, 'published' => true, 'created_at' => $now, 'updated_at' => $now]]);

    $this->map = Map::factory()->create();
    $this->user = User::factory()->has(Character::factory(['name' => 'LuigiSquirrel'])->has(MapAccess::factory(['permission' => Permission::Member])->for($this->map)))->create();
    $this->user->update(['preferred_character_id' => $this->user->characters()->value('id')]);
    actingAs($this->user->fresh());
    $this->daisy = placeMapSolarsystem($this->map, 31000801);
    $this->delta = placeMapSolarsystem($this->map, 31000802);
    $this->bravo = placeMapSolarsystem($this->map, 31000803);
    foreach (['daisy' => 'Daisy', 'delta' => 'D', 'bravo' => 'B'] as $system => $alias) {
        $this->{$system}->update(['alias' => $alias]);
    }
    $this->toDelta = visitorPipe($this->map, $this->daisy, $this->delta);
});

function visitorPipe(Map $map, MapSolarsystem $from, MapSolarsystem $to): MapConnection
{
    return MapConnection::factory()->for($map)->create(['from_map_solarsystem_id' => $from->id, 'to_map_solarsystem_id' => $to->id]);
}

function visitorScan(MapSolarsystem $system, string ...$ships): void
{
    $rows = array_map(fn (string $name): string => "33697\t{$name}\tProspect\t-", $ships);
    postJson(route('map-solarsystems.intel.entries.store', $system), ['kind' => 'dscan', 'pilot' => 'LuigiSquirrel', 'body' => implode("\n", [...$rows, "45036\tJ1 - Star\tSun G5 (Pink)\t8.9 AU"])])->assertSuccessful();
}

function visitorCamera(MapConnection $connection, User $user): MapCamera
{
    return MapCamera::query()->create(['map_id' => $connection->map_id, 'user_id' => $user->id, 'name' => 'Delta', 'kind' => 'hole', 'path' => MapCamera::newPath(), 'quality' => '480p2', 'status' => 'standby', 'detect' => true, 'map_connection_id' => $connection->id, 'last_seen_at' => now()]);
}

function visitorJump(MapCamera $camera, array $fields = []): void
{
    MapCameraEvent::query()->create(['map_camera_id' => $camera->id, 'map_id' => $camera->map_id, 'map_connection_id' => $camera->map_connection_id, 'kind' => 'activation', 'strength' => 80, 'state' => 'new', 'happened_at' => now(), 'expires_at' => now()->addDay(), ...$fields]);
}

function visitorBoard(Map $map): array
{
    return getJson(route('maps.watch-board', $map))->assertOk()->json('visitors');
}

it('follows a stranger out through the watched hole and back', function () {
    $camera = visitorCamera($this->toDelta, $this->user);
    $this->travel(1)->minutes();
    $camera->update(['last_seen_at' => now()]);
    visitorScan($this->daisy, 'P-2');
    expect(visitorBoard($this->map))->toHaveCount(1)
        ->and(visitorBoard($this->map)[0])->toMatchArray(['ship' => 'P-2', 'type' => 'Prospect', 'type_id' => 33697, 'state' => 'here', 'system' => 'Daisy', 'watched' => ['D'], 'open' => []]);

    $this->travel(1)->minutes();
    $camera->update(['last_seen_at' => now()]);
    visitorScan($this->daisy);
    expect(visitorBoard($this->map)[0])->toMatchArray(['state' => 'missing', 'watched' => ['D']]);

    visitorJump($camera, ['state' => 'confirmed', 'side' => 'friendly']);
    visitorJump($camera, ['state' => 'dismissed']);
    expect(visitorBoard($this->map)[0]['state'])->toBe('missing');

    visitorJump($camera);
    visitorJump($camera, ['happened_at' => now()->addSeconds(3)]);
    expect(visitorBoard($this->map)[0]['state'])->toBe('crossed')
        ->and(visitorBoard($this->map)[0]['crossings'])->toHaveCount(1);

    visitorJump($camera, ['happened_at' => now()->addSeconds(50)]);
    expect(visitorBoard($this->map)[0]['state'])->toBe('back');

    $this->travel(2)->minutes();
    visitorScan($this->delta, 'P-2');
    expect(visitorBoard($this->map)[0])->toMatchArray(['state' => 'here', 'system' => 'D']);
});

it('keeps a hole nobody watched the whole time as a way out', function () {
    visitorPipe($this->map, $this->daisy, $this->bravo);
    visitorScan($this->daisy, 'P-2');
    $this->travel(1)->minutes();
    visitorCamera($this->toDelta, $this->user);
    visitorScan($this->daisy);

    $visitor = visitorBoard($this->map)[0];
    expect($visitor['watched'])->toBe([])
        ->and(array_column($visitor['open'], 'name'))->toEqualCanonicalizing(['D', 'B'])
        ->and(collect($visitor['open'])->firstWhere('name', 'D')['watched_since'])->not->toBeNull()
        ->and(collect($visitor['open'])->firstWhere('name', 'B')['watched_since'])->toBeNull();
});

it('watches from when the camera came to this hole, or came back', function () {
    $camera = visitorCamera($this->toDelta, $this->user);
    $start = $camera->fresh()->pinned_at;
    $this->travel(1)->minutes();
    $camera->fresh()->update(['last_seen_at' => now()]);
    expect($camera->fresh()->pinned_at->equalTo($start))->toBeTrue();

    $this->travel(10)->minutes();
    $camera->fresh()->update(['last_seen_at' => now()]);
    expect($camera->fresh()->pinned_at->gt($start))->toBeTrue();

    $camera->fresh()->update(['map_connection_id' => null]);
    expect($camera->fresh()->pinned_at)->toBeNull();
});

it('leaves out our own ships, and strangers in known space', function () {
    DB::table('character_statuses')->updateOrInsert(['character_id' => $this->user->characters()->value('id')], ['ship_name' => 'Gas Bag', 'ship_type_id' => 33697, 'solarsystem_id' => 31000801, 'is_online' => true, 'created_at' => now(), 'updated_at' => now()]);
    visitorScan($this->daisy, 'Gas Bag');
    visitorScan(placeMapSolarsystem($this->map, 30009001), 'Someone');
    expect(MapVisitor::query()->count())->toBe(0);
});

it('names the pilot, and forgets a ship that turns out to be ours', function () {
    visitorScan($this->daisy, "Charine Saissore's Prospect", 'P-2');
    $board = collect(visitorBoard($this->map))->keyBy('ship');
    expect($board["Charine Saissore's Prospect"]['pilot'])->toBe('Charine Saissore')
        ->and($board['P-2']['pilot'])->toBeNull();

    putJson(route('map-visitors.update', $board['P-2']['id']), ['pilot_name' => 'Charine Saissore', 'pilot_id' => 2122955410])->assertOk();
    putJson(route('map-visitors.update', $board["Charine Saissore's Prospect"]['id']), ['ours' => true])->assertOk();
    visitorScan($this->daisy, "Charine Saissore's Prospect", 'P-2');
    expect(visitorBoard($this->map))->toHaveCount(1)
        ->and(visitorBoard($this->map)[0]['pilot_id'])->toBe(2122955410);
});

it('takes a ship on combat probes for the one already followed', function () {
    $probe = "CMX-188\tShip\tExpedition Frigate\tProspect\t100.0%\t1.00 AU\nZNW-625\tShip\t\t\t8.6%\t2 AU";
    postJson(route('map-solarsystems.combat-scan', $this->daisy), ['body' => $probe, 'pilot' => 'LuigiSquirrel'])->assertCreated();
    expect(visitorBoard($this->map)[0])->toMatchArray(['ship' => '', 'type' => 'Prospect', 'state' => 'here']);

    visitorScan($this->daisy, 'P-2');
    postJson(route('map-solarsystems.combat-scan', $this->daisy), ['body' => $probe])->assertCreated();
    expect(visitorBoard($this->map))->toHaveCount(1)
        ->and(visitorBoard($this->map)[0]['ship'])->toBe('P-2');
});

it('lets only members change a visitor', function () {
    visitorScan($this->daisy, 'P-2');
    $visitor = MapVisitor::query()->sole();
    $viewer = User::factory()->has(Character::factory()->has(MapAccess::factory(['permission' => Permission::Viewer])->for($this->map)))->create();
    $viewer->update(['preferred_character_id' => $viewer->characters()->value('id')]);
    actingAs($viewer->fresh());
    putJson(route('map-visitors.update', $visitor), ['ours' => true])->assertForbidden();
    postJson(route('map-solarsystems.combat-scan', $this->daisy), ['body' => 'x'])->assertForbidden();
});

it('does not take a hostile jump logged by hand for one of ours', function () {
    $camera = visitorCamera($this->toDelta, $this->user);
    postJson(route('map-connection-jumps.store'), ['map_connection_id' => $this->toDelta->id, 'direction' => 'outbound', 'side' => 'hostile', 'ship_type_id' => 33697])->assertRedirect();
    postJson(route('map-cameras.events.store', $camera), ['kind' => 'activation'])->assertCreated()->assertJsonMissing(['friendly' => true]);
    expect(MapCameraEvent::query()->sole()->side)->toBeNull();
});

it('counts a hole the camera cannot see as unwatched until it has it back', function () {
    $camera = visitorCamera($this->toDelta, $this->user);
    $says = fn (string $kind) => postJson(route('map-cameras.events.store', $camera), ['kind' => $kind, 'strength' => 100])->assertCreated();
    $this->travel(1)->minutes();
    visitorScan($this->daisy, 'P-2');
    expect(visitorBoard($this->map)[0])->toMatchArray(['watched' => ['D'], 'open' => []]);

    $says('blind');
    $camera->refresh();
    expect($camera->blind_since)->not->toBeNull()
        ->and($camera->pinned_at)->toBeNull()
        ->and(visitorBoard($this->map)[0])->toMatchArray(['watched' => [], 'open' => [['name' => 'D', 'watched_since' => null]]]);

    // Checking in doesn't make it watched.
    patchJson(route('map-cameras.update', $camera), ['status' => 'standby', 'blind' => true])->assertOk()->assertJsonPath('camera.blind_since', $camera->blind_since->toIso8601String());
    expect($camera->refresh()->pinned_at)->toBeNull();

    $this->travel(1)->minutes();
    $says('sighted');
    expect($camera->refresh()->blind_since)->toBeNull()
        ->and(visitorBoard($this->map)[0]['watched'])->toBe([])
        ->and(visitorBoard($this->map)[0]['open'][0]['watched_since'])->not->toBeNull()
        // Nothing for anyone to answer.
        ->and(MapCameraEvent::query()->where('state', 'new')->count())->toBe(0);
});

it('forgets that a hole was out of view when the camera moves to another one, or says it is not', function () {
    $camera = visitorCamera($this->toDelta, $this->user);
    postJson(route('map-cameras.events.store', $camera), ['kind' => 'blind'])->assertCreated();
    patchJson(route('map-cameras.update', $camera), ['status' => 'standby', 'blind' => false])->assertOk()->assertJsonPath('camera.blind_since', null);
    postJson(route('map-cameras.events.store', $camera), ['kind' => 'blind'])->assertCreated();
    $other = visitorPipe($this->map, $this->daisy, $this->bravo);
    $camera->refresh()->update(['map_connection_id' => $other->id]);
    expect($camera->refresh()->blind_since)->toBeNull()->and($camera->pinned_at)->not->toBeNull();
});

it('remembers for a month who was in the home system', function () {
    $this->map->update(['home_solarsystem_id' => $this->daisy->solarsystem_id]);
    $strangers = fn (): array => getJson(route('maps.watch-board', $this->map))->assertOk()->json('strangers');
    $this->travelTo(now()->startOfDay()->addHours(10));
    visitorScan($this->daisy, 'P-2', 'Stays');
    visitorScan($this->delta, 'Elsewhere');
    expect($strangers())->toBe([]);

    $this->travel(1)->hours();
    visitorScan($this->daisy, 'Stays');
    $this->travel(2)->days();
    visitorScan($this->daisy, 'P-2');
    $this->travel(13)->hours();

    $seen = collect($strangers())->keyBy('ship');
    expect($seen->keys()->all())->toBe(['P-2', 'Stays'])
        ->and($seen['P-2'])->toMatchArray(['type' => 'Prospect', 'type_id' => 33697, 'days' => 2, 'left_scan' => null])
        ->and($seen['Stays'])->toMatchArray(['days' => 1, 'left_scan' => null]);

    MapVisitor::query()->where('ship_name', 'Stays')->update(['ours' => true]);
    expect(array_column($strangers(), 'ship'))->toBe(['P-2']);
    $this->travel(31)->days();
    expect($strangers())->toBe([]);
});

it('says when a stranger at home went off the scan', function () {
    $this->map->update(['home_solarsystem_id' => $this->daisy->solarsystem_id]);
    visitorScan($this->daisy, 'P-2');
    $this->travel(1)->hours();
    $gone = now();
    visitorScan($this->daisy);
    $this->travel(20)->hours();

    $stranger = getJson(route('maps.watch-board', $this->map))->json('strangers.0');
    expect(Illuminate\Support\Carbon::parse($stranger['left_scan'])->diffInSeconds($gone, true))->toBeLessThan(2);
});
