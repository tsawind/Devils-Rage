<?php

declare(strict_types=1);

use App\Enums\Permission;
use App\Events\Cameras\CameraActivityEvent;
use App\Events\Cameras\CameraControlEvent;
use App\Models\Character;
use App\Models\CharacterStatus;
use App\Models\Map;
use App\Models\MapAccess;
use App\Models\MapCamera;
use App\Models\MapCameraEvent;
use App\Models\MapConnection;
use App\Models\MapVisitor;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\put;

/**
 * 31 Dec: Luigi watched Daisy's hole and went scanning: his watch goes off when he leaves the
 * system, and nothing his client shows elsewhere counts for that hole.
 */
beforeEach(function (): void {
    config(['cameras.secret' => str_repeat('s', 64), 'cameras.rtc_url' => 'https://mapper.test/rtc']);
    $now = now();
    DB::table('categories')->insertOrIgnore([['id' => 6, 'name' => 'Ship', 'created_at' => $now, 'updated_at' => $now], ['id' => 11, 'name' => 'Entity', 'created_at' => $now, 'updated_at' => $now]]);
    DB::table('groups')->insertOrIgnore([['id' => 830, 'name' => 'Covert Ops', 'category_id' => 6, 'created_at' => $now, 'updated_at' => $now]]);
    DB::table('types')->insertOrIgnore([['id' => 11172, 'name' => 'Helios', 'group_id' => 830, 'published' => true, 'created_at' => $now, 'updated_at' => $now]]);

    $this->map = Map::factory()->create();
    $this->user = User::factory()->has(Character::factory(['name' => 'LuigiSquirrel'])->has(MapAccess::factory(['permission' => Permission::Member])->for($this->map)))->create();
    $this->luigi = Character::query()->findOrFail($this->user->characters()->value('id'));
    $this->marsella = Character::query()->findOrFail(Character::factory()->for($this->user)->create(['name' => 'Marsella Scepter'])->id);
    $this->user->update(['preferred_character_id' => $this->luigi->id]);
    actingAs($this->user->fresh());
    $this->daisy = placeMapSolarsystem($this->map, 31000811);
    $this->alpha = placeMapSolarsystem($this->map, 31000812);
    $this->pipe = MapConnection::factory()->for($this->map)->create(['from_map_solarsystem_id' => $this->daisy->id, 'to_map_solarsystem_id' => $this->alpha->id]);
    foreach ([$this->luigi, $this->marsella] as $pilot) {
        CharacterStatus::query()->updateOrCreate(['character_id' => $pilot->id], ['solarsystem_id' => $this->daisy->solarsystem_id, 'is_online' => true]);
    }
});

function watchFrom(Map $map, Character $pilot, MapConnection $pipe, string $name = 'Hole'): MapCamera
{
    $id = postJson(route('maps.cameras.store', $map), ['name' => $name, 'kind' => 'watch', 'detect' => true, 'character_id' => $pilot->id, 'map_connection_id' => $pipe->id])->assertCreated()->json('camera.id');

    return MapCamera::query()->findOrFail($id);
}

function goesTo(Character $pilot, int $solarsystemId): void
{
    CharacterStatus::query()->where('character_id', $pilot->id)->firstOrFail()->update(['solarsystem_id' => $solarsystemId]);
}

it('turns a watch off when its character leaves the system, and on again when they are back', function () {
    $hole = watchFrom($this->map, $this->luigi, $this->pipe);
    watchFrom($this->map, $this->luigi, $this->pipe, 'Luigi-Overview');
    expect($hole->watching_from_id)->toBe($this->daisy->solarsystem_id)
        ->and($this->pipe->refresh()->mass_watched_by_name)->toBe('LuigiSquirrel');
    Event::fake([CameraActivityEvent::class]);

    goesTo($this->luigi, $this->alpha->solarsystem_id);

    expect($hole->refresh()->left_at)->not->toBeNull()
        ->and($hole->pinned_at)->toBeNull()
        ->and($this->pipe->refresh()->mass_watched_at)->toBeNull();
    // Said once for the hole, not once for every box on it.
    Event::assertDispatchedTimes(CameraActivityEvent::class, 1);
    expect(getJson(route('maps.cameras.index', $this->map))->json('cameras.0.blind_since'))->not->toBeNull();

    goesTo($this->luigi, $this->daisy->solarsystem_id);

    expect($hole->refresh()->left_at)->toBeNull()
        ->and($hole->pinned_at)->not->toBeNull()
        ->and($this->pipe->refresh()->mass_watched_by_name)->toBe('LuigiSquirrel');
});

it('turns the watching off on the client that left, and only on that one', function () {
    watchFrom($this->map, $this->luigi, $this->pipe);
    watchFrom($this->map, $this->luigi, $this->pipe, 'Luigi-Overview');
    watchFrom($this->map, $this->marsella, $this->pipe);
    Event::fake([CameraControlEvent::class]);

    // Through the hole itself: its other end is another system too.
    goesTo($this->luigi, $this->alpha->solarsystem_id);

    Event::assertDispatchedTimes(CameraControlEvent::class, 1);
    Event::assertDispatched(CameraControlEvent::class, fn (CameraControlEvent $event): bool => $event->client === 'LuigiSquirrel' && $event->on === false && $event->pin === '' && $event->user_id === $this->user->id && $event->map_id === $this->map->id);

    // Back again, and on: nothing more is asked of it.
    goesTo($this->luigi, $this->daisy->solarsystem_id);
    Event::assertDispatchedTimes(CameraControlEvent::class, 1);
});

it('asks nothing of a client that stayed, or that watches nothing', function () {
    watchFrom($this->map, $this->luigi, $this->pipe);
    postJson(route('maps.cameras.store', $this->map), ['name' => 'Screen', 'kind' => 'screen', 'character_id' => $this->marsella->id])->assertCreated();
    Event::fake([CameraControlEvent::class]);

    CharacterStatus::query()->where('character_id', $this->luigi->id)->firstOrFail()->update(['ship_name' => 'Renamed']);
    goesTo($this->marsella, $this->alpha->solarsystem_id);

    Event::assertNotDispatched(CameraControlEvent::class);
});

it('takes nothing from a watch whose character is elsewhere', function () {
    $hole = watchFrom($this->map, $this->luigi, $this->pipe);
    goesTo($this->luigi, $this->alpha->solarsystem_id);

    foreach (['activation', 'scan_new', 'shrunk', 'sighted'] as $kind) {
        postJson(route('map-cameras.events.store', $hole), ['kind' => $kind])->assertSuccessful()->assertJson(['ignored' => true]);
    }

    expect(MapCameraEvent::query()->pluck('kind')->all())->toBe(['left']);
});

it('hands the watching over to whoever still watches the hole', function () {
    watchFrom($this->map, $this->luigi, $this->pipe);
    watchFrom($this->map, $this->marsella, $this->pipe);

    goesTo($this->luigi, $this->alpha->solarsystem_id);

    expect($this->pipe->refresh()->mass_watched_by_name)->toBe('Marsella Scepter')
        ->and($this->pipe->mass_watched_at)->not->toBeNull();
});

it('leaves a camera that is on nothing alone', function () {
    $id = postJson(route('maps.cameras.store', $this->map), ['name' => 'Screen', 'kind' => 'watch', 'detect' => true, 'character_id' => $this->luigi->id])->assertCreated()->json('camera.id');

    goesTo($this->luigi, $this->alpha->solarsystem_id);

    expect(MapCamera::query()->findOrFail($id)->left_at)->toBeNull();
});

function luigiScans(int $system, string $body): void
{
    postJson(route('map-solarsystems.intel.entries.store', $system), ['kind' => 'dscan', 'pilot' => 'LuigiSquirrel', 'body' => $body])->assertSuccessful();
}

it('notes drifters from a D-scan, and only doubts them when a later one has none', function () {
    $drifters = implode("\n", array_fill(0, 3, "37473\tDrifter Response Battleship\tDrifter Response Battleship\t39 km"));
    luigiScans($this->alpha->id, $drifters."\n45038\tJ1 - Star\tSun G3 (Pink Small)\t3.4 AU");

    expect($this->alpha->refresh()->drifters)->toBe(3)->and($this->alpha->drifters_missed_at)->toBeNull();

    luigiScans($this->alpha->id, "45038\tJ1 - Star\tSun G3 (Pink Small)\t3.4 AU");

    expect($this->alpha->refresh()->drifters)->toBe(3)->and($this->alpha->drifters_missed_at)->not->toBeNull();
});

it('lets drifters be noted and taken off by hand', function () {
    put(route('map-solarsystems.update', $this->alpha), ['drifters' => 2])->assertRedirect();
    expect($this->alpha->refresh()->drifters)->toBe(2)->and($this->alpha->drifters_at)->not->toBeNull();

    put(route('map-solarsystems.update', $this->alpha), ['drifters' => null])->assertRedirect();
    expect($this->alpha->refresh()->drifters)->toBeNull();
});

it('puts a copied pilot link on the ship it names', function () {
    luigiScans($this->alpha->id, "11172\t♙+ e2-e4 Scan\tHelios\t-\n45038\tJ1 - Star\tSun G3 (Pink Small)\t3.4 AU");
    postJson(route('map-solarsystems.visitor-pilot', $this->alpha), ['body' => 'Proizvodilka Denson (Helios) ', 'pilot' => 'LuigiSquirrel'])->assertSuccessful()->assertJson(['pilot' => 'Proizvodilka Denson', 'type' => 'Helios']);

    $visitor = MapVisitor::query()->sole();
    expect($visitor->pilot_name)->toBe('Proizvodilka Denson')->and($visitor->ship_name)->toBe('♙+ e2-e4 Scan');
});

it('knows a pilot link without a scan before it, and leaves structures and our own alone', function (string $text, int $visitors) {
    postJson(route('map-solarsystems.visitor-pilot', $this->alpha), ['body' => $text])->assertSuccessful();

    expect(MapVisitor::query()->count())->toBe($visitors);
})->with([
    'a stranger' => ['Proizvodilka Denson (Helios)', 1],
    'a structure' => ['J101647 - Initiative Ganker (The Ganking Covenant)', 0],
    'one of ours' => ['Marsella Scepter (Helios)', 0],
]);
