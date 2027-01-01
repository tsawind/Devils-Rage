<?php

declare(strict_types=1);

use App\Enums\ConnectionType;
use App\Enums\Permission;
use App\Enums\ShipSize;
use App\Models\Character;
use App\Models\CharacterStatus;
use App\Models\Group;
use App\Models\Map;
use App\Models\MapAccess;
use App\Models\MapConnection;
use App\Models\Type;
use App\Models\User;
use App\Support\JumpHull;
use App\Support\JumpPlanner;
use App\Support\WayIn;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;
use function Pest\Laravel\putJson;

/**
 * 30 Dec: "Bring a pilot here". A small galaxy on one line (light years from the exit):
 *
 *   Exit 0 (low) - Near 3 (low) - Gap 6.5 (low) - Mid 9 (high) - Pilot 11 (high) - Back 12 (high) - Round 7 (high)
 *
 * From Pilot: 2 gates (1 lowsec) to Gap, or 2 highsec gates the other way to Round.
 */
const WAY_EXIT = 30000900;
const WAY_NEAR = 30000901;
const WAY_GAP = 30000902;
const WAY_MID = 30000903;
const WAY_PILOT = 30000904;
const WAY_BACK = 30000905;
const WAY_FAR = 30000906;
const WAY_ROUND = 30000907;
const WAY_HOME = 31000900;

/** @return array{0: array<int, array{id: int, name: string, security: float, region_id: int, x: float, y: float, z: float}>, 1: array<int, list<int>>} */
function wayInGalaxy(): array
{
    $systems = [];
    foreach ([[WAY_EXIT, 'Exit', 0.3, 0.0], [WAY_NEAR, 'Near', 0.2, 3.0], [WAY_GAP, 'Gap', 0.4, 6.5], [WAY_MID, 'Mid', 0.5, 9.0], [WAY_PILOT, 'Pilot', 0.8, 10.0], [WAY_BACK, 'Back', 0.9, 12.0], [WAY_FAR, 'Far', 0.7, 13.0], [WAY_ROUND, 'Round', 0.6, 7.0]] as [$id, $name, $security, $ly]) {
        $systems[$id] = ['id' => $id, 'name' => $name, 'security' => $security, 'region_id' => 1, 'x' => $ly * JumpPlanner::METERS_PER_LIGHTYEAR, 'y' => 0.0, 'z' => 0.0];
    }
    $gates = [];
    foreach ([[WAY_EXIT, WAY_NEAR], [WAY_NEAR, WAY_GAP], [WAY_GAP, WAY_MID], [WAY_MID, WAY_PILOT], [WAY_PILOT, WAY_BACK], [WAY_BACK, WAY_FAR], [WAY_FAR, WAY_ROUND]] as [$one, $two]) {
        $gates[$one][] = $two;
        $gates[$two][] = $one;
    }

    return [$systems, $gates];
}

/** @return array{0: Map, 1: User, 2: Character} your pilot in this ship group, on a map whose exit is linked to home by a hole of this size */
function wayInScene(int $groupId, ?ShipSize $size = ShipSize::Large, int $at = WAY_PILOT): array
{
    [$systems, $gates] = wayInGalaxy();
    Cache::put('jump-planner:systems', $systems);
    Cache::put('jump-planner:gates', $gates);
    Http::fake(['*system_kills*' => Http::response([['system_id' => WAY_BACK, 'ship_kills' => 3, 'npc_kills' => 1, 'pod_kills' => 0]])]);

    $map = Map::factory()->create(['home_solarsystem_id' => makeSolarsystem(WAY_HOME)]);
    $user = User::factory()
        ->has(Character::factory(['name' => 'Tsawind'])->has(MapAccess::factory(['permission' => Permission::Member, 'is_owner' => true])->for($map)))
        ->create();
    $character = $user->characters()->firstOrFail();
    $user->update(['preferred_character_id' => $character->id]);

    DB::table('categories')->insertOrIgnore(['id' => 6, 'name' => 'Ship']);
    Group::query()->forceCreate(['id' => $groupId, 'name' => 'Jump ship', 'category_id' => 6, 'published' => true]);
    $ship = Type::query()->forceCreate(['id' => 990000 + $groupId, 'name' => 'Test Hull', 'group_id' => $groupId, 'published' => true, 'description' => '']);
    makeSolarsystem($at);
    CharacterStatus::query()->create(['character_id' => $character->id, 'solarsystem_id' => $at, 'is_online' => true, 'ship_type_id' => $ship->id]);

    MapConnection::factory()->create([
        'map_id' => $map->id,
        'from_map_solarsystem_id' => placeMapSolarsystem($map, WAY_HOME)->id,
        'to_map_solarsystem_id' => placeMapSolarsystem($map, WAY_EXIT, 300, 300)->id,
        'type' => ConnectionType::Wormhole,
        'ship_size' => $size,
    ]);
    actingAs($user->fresh());

    return [$map, $user, $character];
}

it('offers a Black Ops the highsec way, the shorter lowsec way and meeting the cyno pilot halfway', function (): void {
    [$map, , $character] = wayInScene(898);

    $plan = getJson(route('maps.way-in.show', ['map' => $map, 'to' => WAY_EXIT, 'character' => $character->id]))->assertOk()->json();

    expect($plan['ok'])->toBeTrue()
        ->and($plan['fits'])->toBe('yes')
        ->and($plan['jump'])->toMatchArray(['hull' => 'Black Ops', 'jdc' => 4, 'assumed' => true, 'range_ly' => 7.2, 'now' => null])
        ->and($plan['jump']['safest'])->toMatchArray(['gates' => 3, 'low' => 0, 'ly' => 7])
        ->and($plan['jump']['safest']['to']['name'])->toBe('Round')
        ->and($plan['jump']['safest']['kills'])->toBe([['id' => WAY_BACK, 'name' => 'Back', 'security' => 0.9, 'kills' => 3]])
        ->and($plan['jump']['fastest'])->toMatchArray(['gates' => 2, 'low' => 1, 'ly' => 6.5])
        ->and($plan['jump']['meet'])->toMatchArray(['gates' => 0, 'cyno_gates' => 1, 'first_ly' => 7, 'second_ly' => 3])
        ->and($plan['jump']['meet']['cyno']['name'])->toBe('Near')
        ->and($plan['gates']['safest'])->toMatchArray(['gates' => 4, 'low' => 3]);
});

it('says when the pilot is in range right now', function (): void {
    [$map, , $character] = wayInScene(898, at: WAY_ROUND);

    $plan = getJson(route('maps.way-in.show', ['map' => $map, 'to' => WAY_EXIT, 'character' => $character->id]))->json();

    expect($plan['jump']['now'])->toBe(['ly' => 7, 'fuel' => null])->and($plan['jump']['safest'])->toBeNull();
});

it('lists your other pilots by how far the cyno is, the ones you keep safe last', function (): void {
    [$map, $user, $character] = wayInScene(898);
    $put = function (string $name, int $at, bool $online, bool $safe) use ($user): Character {
        makeSolarsystem($at);
        $pilot = Character::factory()->create(['user_id' => $user->id, 'name' => $name]);
        $pilot->forceFill(['keep_safe' => $safe])->save();
        CharacterStatus::query()->create(['character_id' => $pilot->id, 'solarsystem_id' => $at, 'is_online' => $online]);

        return $pilot;
    };
    $put('Mario', WAY_EXIT, true, true);
    $put('Luigi', WAY_GAP, true, false);
    $put('Toad', WAY_NEAR, true, false);
    $put('Asleep', WAY_NEAR, false, false);

    $lighters = getJson(route('maps.way-in.show', ['map' => $map, 'to' => WAY_EXIT, 'character' => $character->id]))->assertOk()->json('jump.lighters');

    expect(array_column($lighters, 'name'))->toBe(['Toad', 'Luigi', 'Mario'])
        ->and(array_column($lighters, 'gates'))->toBe([1, 2, 0])
        ->and(array_column($lighters, 'keep_safe'))->toBe([false, false, true]);
});

it('lets only the owner say a pilot is too valuable to light', function (): void {
    $user = User::factory()->create();
    $mine = Character::factory()->create(['user_id' => $user->id]);
    $theirs = Character::factory()->create();
    actingAs($user);

    putJson(route('characters.keep-safe.update', $mine), ['keep_safe' => true])->assertOk()->assertJson(['keep_safe' => true]);
    expect($mine->fresh()?->keep_safe)->toBeTrue();
    putJson(route('characters.keep-safe.update', $mine), [])->assertJsonValidationErrors('keep_safe');
    putJson(route('characters.keep-safe.update', $theirs), ['keep_safe' => true])->assertForbidden();
});

it('keeps capitals out of highsec and says when the hole home is too small', function (): void {
    [$map, , $character] = wayInScene(485, ShipSize::Large, WAY_GAP);

    $plan = getJson(route('maps.way-in.show', ['map' => $map, 'to' => WAY_EXIT, 'character' => $character->id]))->json();

    expect($plan['fits'])->toBe('no')
        ->and($plan['gates'])->toBeNull()
        ->and($plan['jump'])->toMatchArray(['hull' => 'Dreadnought', 'range_ly' => 6.3, 'cyno' => 'a normal cyno'])
        ->and($plan['jump']['fastest'])->toBeNull()
        ->and($plan['jump']['safest'])->toMatchArray(['gates' => 1, 'low' => 1, 'ly' => 3])
        ->and(array_column($plan['jump']['hops']['stops'], 'name'))->toBe(['Near', 'Exit']);
});

it('says it does not know when a hole on the way has no size', function (): void {
    [$map, , $character] = wayInScene(485, null, WAY_GAP);

    expect(getJson(route('maps.way-in.show', ['map' => $map, 'to' => WAY_EXIT, 'character' => $character->id]))->json('fits'))->toBe('unknown');
});

it('lists every pilot with its distance to the chain', function (): void {
    [$map, , $character] = wayInScene(898);

    $pilot = getJson(route('maps.ways-in.index', $map))->assertOk()->json('pilots.0');

    expect($pilot)->toMatchArray(['character_id' => $character->id, 'name' => 'Tsawind', 'online' => true, 'hull' => 'Black Ops'])
        ->and($pilot['gates']['fastest'])->toMatchArray(['gates' => 4, 'low' => 3])
        ->and($pilot['gates']['fastest']['exit']['id'])->toBe(WAY_EXIT)
        ->and($pilot['jump'])->toMatchArray(['gates' => 3, 'low' => 0, 'ly' => 7])
        ->and($pilot['jump']['exit']['name'])->toBe('Exit');
});

it('does not send a capital to an exit its holes are too small for', function (): void {
    [$map] = wayInScene(485, ShipSize::Large, WAY_GAP);

    expect(getJson(route('maps.ways-in.index', $map))->json('pilots.0.jump'))->toBeNull();
});

it('only plans for your own pilots, and only on maps you can see', function (): void {
    [$map] = wayInScene(898);
    $other = Character::factory()->for(User::factory())->create();

    getJson(route('maps.way-in.show', ['map' => $map, 'to' => WAY_EXIT, 'character' => $other->id]))->assertOk()->assertJson(['ok' => false]);

    actingAs(User::factory()->has(Character::factory())->create());
    getJson(route('maps.ways-in.index', $map))->assertForbidden();
});

it('puts waypoints wherever autopilot could leave the safe way', function (): void {
    [$systems, $gates] = wayInGalaxy();
    // A lowsec shortcut from Pilot to Round.
    $gates[WAY_PILOT][] = WAY_GAP;
    $gates[WAY_GAP] = [...$gates[WAY_GAP], WAY_PILOT, WAY_ROUND];
    $gates[WAY_ROUND][] = WAY_GAP;
    $wayIn = new WayIn($systems, $gates);

    expect($wayIn->waypoints([WAY_PILOT, WAY_BACK, WAY_FAR, WAY_ROUND]))->toBe([WAY_FAR, WAY_ROUND]);
});

it('knows every jump hull: range, fuel and whether it may enter highsec', function (int $group, int $jdc, float $range, ?int $fuel, bool $highsec): void {
    $hull = JumpHull::ofGroup($group);

    expect($hull?->range($jdc))->toBe($range)->and($hull?->fuel(5.0, 4))->toBe($fuel)->and($hull?->highsec)->toBe($highsec);
})->with([
    'Black Ops IV' => [898, 4, 7.2, 2100, true],
    'Dreadnought V' => [485, 5, 7.0, 9000, false],
    'Command Carrier V' => [5120, 5, 7.5, 9000, false],
    'Jump Freighter V' => [902, 5, 10.0, null, true],
]);

it('is not a jump hull', fn () => expect(JumpHull::ofGroup(25))->toBeNull()->and(JumpHull::ofGroup(null))->toBeNull());
