<?php

declare(strict_types=1);

use App\Actions\Tracking\CloneWakeAction;
use App\Actions\Tracking\ReportAppLocationAction;
use App\Http\Resources\CharacterStatusResource;
use App\Jobs\Characters\UpdateCharacterLocation;
use App\Models\Category;
use App\Models\Character;
use App\Models\CharacterStatus;
use App\Models\Group;
use App\Models\Map;
use App\Models\MapConnection;
use App\Models\MapConnectionJump;
use App\Models\MapSolarsystem;
use App\Models\MapUserSetting;
use App\Models\Signature;
use App\Models\Solarsystem;
use App\Models\Type;
use Illuminate\Http\Request;
use NicolasKion\Esi\DTO\EsiResult;
use NicolasKion\Esi\DTO\Location;
use NicolasKion\Esi\DTO\Ship;
use NicolasKion\Esi\Esi;

/**
 * 30 Dec (Tsa: "Is there any way to tell that Tsawind Gallente died (I self destructed)"): his pilot
 * woke up in his home station and the map drew a hole to it.
 */
const WAKE_HOME = 31000501;
const WAKE_STATION_SYSTEM = 30000501;

/**
 * @return array{character: Character, status: CharacterStatus, map: Map, home: MapSolarsystem}
 */
function pilotInHome(): array
{
    $character = Character::query()->findOrFail(Character::factory()->create()->id);
    $map = Map::factory()->create();
    MapUserSetting::query()->create(['map_id' => $map->id, 'user_id' => $character->user_id, 'tracking_allowed' => true, 'is_tracking' => true]);
    $home = placeMapSolarsystem($map, WAKE_HOME);
    makeSolarsystem(WAKE_STATION_SYSTEM);
    Category::query()->firstOrCreate(['id' => 6], ['name' => 'Ship']);
    Group::query()->firstOrCreate(['id' => 29], ['name' => 'Capsule', 'category_id' => 6]);
    Type::query()->firstOrCreate(['id' => 670], ['name' => 'Capsule', 'group_id' => 29, 'mass' => 32_000]);
    $status = CharacterStatus::query()->create(['character_id' => $character->id, 'solarsystem_id' => WAKE_HOME, 'ship_item_id' => 9001, 'is_online' => true]);

    return ['character' => $character, 'status' => $status, 'map' => $map, 'home' => $home];
}

/** The app saw the move in the chat log, and the page drew a hole for it. */
function drawnMove(array $pilot): MapConnection
{
    app(ReportAppLocationAction::class)->handle($pilot['character'], Solarsystem::query()->findOrFail(WAKE_STATION_SYSTEM));
    $connection = MapConnection::factory()->create([
        'map_id' => $pilot['map']->id,
        'from_map_solarsystem_id' => $pilot['home']->id,
        'to_map_solarsystem_id' => placeMapSolarsystem($pilot['map'], WAKE_STATION_SYSTEM, 300, 300)->id,
    ]);
    MapConnectionJump::query()->where('character_id', $pilot['character']->id)->update(['map_connection_id' => $connection->id]);

    return $connection;
}

function esiSays(?int $structure, int $shipItem): void
{
    $esi = test()->mock(Esi::class);
    $esi->shouldReceive('getLocation')->andReturn(new EsiResult(data: new Location(solar_system_id: WAKE_STATION_SYSTEM, structure_id: $structure)));
    $esi->shouldReceive('getShip')->andReturn(new EsiResult(data: new Ship(ship_type_id: 670, ship_item_id: $shipItem, ship_name: 'Capsule')));
}

it('takes the hole off again when the pilot woke up in a clone', function (): void {
    $pilot = pilotInHome();
    $connection = drawnMove($pilot);
    $hole = Signature::factory()->create(['map_solarsystem_id' => $pilot['home']->id, 'map_connection_id' => $connection->id, 'signature_id' => 'ABC-123']);
    expect(MapConnectionJump::query()->count())->toBe(1);

    esiSays(1035000000002, 9002);
    UpdateCharacterLocation::dispatchSync($pilot['status']->id);

    expect(MapConnection::query()->whereKey($connection->id)->exists())->toBeFalse()
        ->and(MapSolarsystem::withHidden()->where('map_id', $pilot['map']->id)->where('solarsystem_id', WAKE_STATION_SYSTEM)->exists())->toBeFalse()
        ->and(MapConnectionJump::query()->count())->toBe(0)
        // The hole that was linked to it is still in Daisy.
        ->and(Signature::query()->whereKey($hole->id)->value('map_connection_id'))->toBeNull()
        ->and(Signature::query()->whereKey($hole->id)->exists())->toBeTrue()
        ->and($pilot['status']->refresh()->solarsystem_id)->toBe(WAKE_STATION_SYSTEM);

    $told = new CharacterStatusResource($pilot['status'])->toArray(Request::create('/'))['woke_up'];
    expect($told)->toMatchArray(['from_solarsystem_id' => WAKE_HOME, 'to_solarsystem_id' => WAKE_STATION_SYSTEM, 'died' => true])
        ->and(CloneWakeAction::explains((int) $pilot['character']->user_id, $pilot['home']->id, WAKE_STATION_SYSTEM))->toBeTrue()
        ->and(CloneWakeAction::explains(null, $pilot['home']->id, WAKE_STATION_SYSTEM))->toBeFalse();
});

it('calls it a clone jump when the pilot was docked before', function (): void {
    $pilot = pilotInHome();
    $pilot['status']->update(['structure_id' => 1035000000001]);
    drawnMove($pilot);

    esiSays(1035000000002, 9002);
    UpdateCharacterLocation::dispatchSync($pilot['status']->id);

    expect(CloneWakeAction::woke($pilot['character']->id)['died'])->toBeFalse();
});

it('keeps a real jump: the first look finds it in space, whatever it docks in later', function (): void {
    $pilot = pilotInHome();
    $connection = drawnMove($pilot);

    esiSays(null, 9001);
    UpdateCharacterLocation::dispatchSync($pilot['status']->id);
    esiSays(1035000000002, 9002);
    UpdateCharacterLocation::dispatchSync($pilot['status']->id);

    expect(MapConnection::query()->whereKey($connection->id)->exists())->toBeTrue()
        ->and(MapConnectionJump::query()->count())->toBe(1)
        ->and(CloneWakeAction::woke($pilot['character']->id))->toBeNull();
});

it('keeps the jump of a pilot who docked straight away in the ship it jumped in', function (): void {
    $pilot = pilotInHome();
    $connection = drawnMove($pilot);

    esiSays(1035000000002, 9001);
    UpdateCharacterLocation::dispatchSync($pilot['status']->id);

    expect(MapConnection::query()->whereKey($connection->id)->exists())->toBeTrue();
});

it('never takes off a hole that was there before, or that someone else went through', function (string $case): void {
    $pilot = pilotInHome();
    $connection = drawnMove($pilot);
    if ($case === 'older') {
        MapConnection::query()->whereKey($connection->id)->update(['created_at' => now()->subHour()]);
    } else {
        MapConnectionJump::query()->create(['map_id' => $pilot['map']->id, 'map_connection_id' => $connection->id, 'character_id' => Character::factory()->create()->id, 'from_solarsystem_id' => WAKE_HOME, 'to_solarsystem_id' => WAKE_STATION_SYSTEM, 'mass' => 1]);
    }

    esiSays(1035000000002, 9002);
    UpdateCharacterLocation::dispatchSync($pilot['status']->id);

    expect(MapConnection::query()->whereKey($connection->id)->exists())->toBeTrue()
        ->and(MapConnectionJump::query()->where('character_id', $pilot['character']->id)->count())->toBe(0);
})->with(['older', 'someone else']);

it('leaves a system that was on the map already', function (): void {
    $pilot = pilotInHome();
    $there = placeMapSolarsystem($pilot['map'], WAKE_STATION_SYSTEM, 300, 300);
    app(ReportAppLocationAction::class)->handle($pilot['character'], Solarsystem::query()->findOrFail(WAKE_STATION_SYSTEM));
    $connection = MapConnection::factory()->create(['map_id' => $pilot['map']->id, 'from_map_solarsystem_id' => $pilot['home']->id, 'to_map_solarsystem_id' => $there->id]);

    esiSays(1035000000002, 9002);
    UpdateCharacterLocation::dispatchSync($pilot['status']->id);

    expect(MapConnection::query()->whereKey($connection->id)->exists())->toBeFalse()
        ->and(MapSolarsystem::query()->whereKey($there->id)->exists())->toBeTrue();
});
