<?php

declare(strict_types=1);

use App\Enums\Permission;
use App\Models\Category;
use App\Models\Character;
use App\Models\Group;
use App\Models\IntelEntry;
use App\Models\IntelGroupMember;
use App\Models\IntelStructure;
use App\Models\Killmail;
use App\Models\Map;
use App\Models\MapAccess;
use App\Models\PilotShip;
use App\Models\Type;
use App\Models\User;
use App\Services\NameResolver;
use App\Support\LocalScan;
use App\Support\PilotShips;
use Illuminate\Support\Facades\Cache;
use NicolasKion\Esi\DTO\CharacterAffiliation;
use NicolasKion\Esi\DTO\EsiResult;
use NicolasKion\Esi\DTO\UniverseId;
use NicolasKion\Esi\DTO\UniverseIds;
use NicolasKion\Esi\Esi;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\artisan;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

/**
 * 31 Dec: the Local scanner: a copied member list says who is there, what they fly and whether they
 * live in our chain.
 */
const LOCAL_STRANGERS = ['Ada Vex' => [92000001, 98000001, 99000001], 'Bron Tarrow' => [92000002, 98000001, 99000001], 'Cass Orlo' => [92000003, 98000002, null]];

function localMember(Map $map, Permission $permission = Permission::Member): User
{
    $user = User::factory()->has(Character::factory(['name' => 'LuigiSquirrel'])->has(MapAccess::factory(['permission' => $permission])->for($map)))->create();
    $user->update(['preferred_character_id' => $user->characters()->value('id')]);

    return $user->fresh();
}

/** EVE's public lookup, knowing only the strangers above (and whoever is passed along). */
function fakeLocalEsi(array $also = []): void
{
    $known = [...LOCAL_STRANGERS, ...$also];
    $esi = test()->mock(Esi::class);
    $esi->shouldReceive('getIds')->andReturnUsing(fn (array $names): EsiResult => new EsiResult(data: new UniverseIds(
        agents: [], alliances: [],
        characters: array_values(array_map(fn (string $name): UniverseId => new UniverseId(id: $known[$name][0], name: $name), array_values(array_intersect($names, array_keys($known))))),
        constellations: [], corporations: [], factions: [], inventory_types: [], regions: [], stations: [], systems: [],
    )));
    $esi->shouldReceive('getAffiliations')->andReturnUsing(fn (array $ids): EsiResult => new EsiResult(data: array_values(array_map(
        fn (array $who): CharacterAffiliation => new CharacterAffiliation($who[0], $who[1], $who[2], null),
        array_filter($known, fn (array $who): bool => in_array($who[0], $ids, true)),
    ))));
    app()->instance(NameResolver::class, new class implements NameResolver
    {
        public function resolve(array $ids): array
        {
            return array_intersect_key([98000001 => 'Vex Mining', 98000002 => 'Orlo Freight', 99000001 => 'Night Shift'], array_flip($ids));
        }
    });
}

function localShip(int $typeId, string $name, int $groupId, string $group): void
{
    Category::query()->firstOrCreate(['id' => 6], ['name' => 'Ship']);
    Group::query()->firstOrCreate(['id' => $groupId], ['name' => $group, 'category_id' => 6]);
    Type::query()->firstOrCreate(['id' => $typeId], ['name' => $name, 'group_id' => $groupId, 'mass' => 1]);
}

function localKill(int $id, int $system, array $attackers, array $victim, string $at): Killmail
{
    return Killmail::query()->create(['id' => $id, 'hash' => 'h'.$id, 'solarsystem_id' => $system, 'time' => $at, 'data' => ['attackers' => $attackers, 'victim' => $victim], 'zkb' => []]);
}

it('knows a member list from other text copied in EVE', function (string $text, ?array $names): void {
    expect(LocalScan::names($text))->toBe($names);
})->with([
    'a list' => ["Ada Vex\r\nBron Tarrow\r\n\r\nO'Neil Mc-Fly 2\r\n", ['Ada Vex', 'Bron Tarrow', "O'Neil Mc-Fly 2"]],
    'twice the same' => ["Ada Vex\nada vex", ['ada vex']],
    'a fit' => ["[Vargur, HD]\nGyrostabilizer II", null],
    'a D-scan' => ["645\tMy ship\tDominix\t2 km", null],
    'chat' => ['[ 2026.12.31 05:00:00 ] Ada Vex > hi', null],
    'nothing' => ["\n \n", null],
]);

it('says who is there, whose they are, what they fly and where they live', function (): void {
    $map = Map::factory()->create();
    actingAs(localMember($map));
    $home = placeMapSolarsystem($map, 31000701);
    $home->update(['alias' => 'A3']);
    $exit = placeMapSolarsystem($map, 30000701, 300);
    fakeLocalEsi();
    localShip(12015, 'Muninn', 358, 'Heavy Assault Cruiser');
    localShip(22456, 'Sabre', 541, 'Interdictor');
    PilotShip::query()->insert([
        ['character_id' => 92000001, 'ship_type_id' => 12015, 'kills' => 5, 'losses' => 1, 'last_solarsystem_id' => 30000142, 'last_at' => now()->subDays(1)],
        ['character_id' => 92000001, 'ship_type_id' => 22456, 'kills' => 2, 'losses' => 0, 'last_solarsystem_id' => 31000701, 'last_at' => now()->subDays(3)],
    ]);
    IntelStructure::query()->create(['map_id' => $map->id, 'solarsystem_id' => 31000701, 'kind' => 'fortizar', 'owner' => 'vex mining', 'state' => 'online', 'seen_at' => now()]);
    IntelGroupMember::query()->create(['map_id' => $map->id, 'member_name' => 'Orlo Freight', 'group_name' => 'NoVac']);

    $scan = postJson(route('maps.local-scans.store', $map), ['text' => "Ada Vex\nBron Tarrow\nCass Orlo\nLuigiSquirrel\nNo Such Pilot", 'solarsystem_id' => $exit->solarsystem_id, 'pilot' => 'LuigiSquirrel'])
        ->assertCreated()->json('scan');

    expect($scan['total'])->toBe(4)
        ->and($scan['ours'])->toBe(1)
        ->and($scan['unknown'])->toBe(['No Such Pilot'])
        ->and(array_column($scan['groups'], 'count', 'name'))->toBe(['Night Shift' => 2, 'Orlo Freight' => 1])
        ->and($scan['groups'][0]['structures'])->toBe(['Fortizar in A3'])
        ->and($scan['groups'][0]['roles'])->toBe(['tackle' => 1])
        ->and($scan['groups'][1]['farm'])->toBe('NoVac');
    $ada = collect($scan['pilots'])->firstWhere('name', 'Ada Vex');
    expect(array_column($ada['ships'], 'count', 'name'))->toBe(['Muninn' => 6, 'Sabre' => 2])
        ->and($ada['here'])->toBe('A3')
        // Our own pilots are counted, never listed.
        ->and(collect($scan['pilots'])->pluck('name')->all())->not->toContain('LuigiSquirrel');

    // The next list says who came and went.
    $next = postJson(route('maps.local-scans.store', $map), ['text' => "Ada Vex\nCass Orlo", 'solarsystem_id' => $exit->solarsystem_id])->json('scan');
    expect($next['change']['went'])->toBe(['Bron Tarrow'])->and($next['change']['came'])->toBe([]);
    expect(getJson(route('maps.local-scans.index', $map))->assertSuccessful()->json('scans'))->toHaveCount(2);
});

it('reads a list without a system but keeps nothing', function (): void {
    $map = Map::factory()->create();
    actingAs(localMember($map));
    fakeLocalEsi();

    postJson(route('maps.local-scans.store', $map), ['text' => 'Ada Vex'])->assertSuccessful()->assertJsonPath('scan.entry_id', null);

    expect(IntelEntry::query()->count())->toBe(0);
});

it('says so when it is no list, or EVE knows nobody on it', function (): void {
    $map = Map::factory()->create();
    actingAs(localMember($map));
    fakeLocalEsi();

    postJson(route('maps.local-scans.store', $map), ['text' => '[Vargur, HD]'])->assertUnprocessable()->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'Ctrl+A'));
    postJson(route('maps.local-scans.store', $map), ['text' => 'Nobody Knows'])->assertUnprocessable();
});

it('is for members only', function (): void {
    $map = Map::factory()->create();
    actingAs(localMember($map, Permission::Viewer));

    postJson(route('maps.local-scans.store', $map), ['text' => 'Ada Vex'])->assertForbidden();
    getJson(route('maps.local-scans.index', $map))->assertForbidden();
});

it('counts what pilots fly from the kills, capsules left out', function (): void {
    makeSolarsystem(31000702);
    $first = localKill(1, 31000702, [['character_id' => 92000001, 'ship_type_id' => 12015], ['ship_type_id' => 12015]], ['character_id' => 92000002, 'ship_type_id' => 670], '2026-12-30 10:00:00');
    $older = localKill(2, 31000703 - 1, [['character_id' => 92000001, 'ship_type_id' => 12015]], ['character_id' => 92000002, 'ship_type_id' => 22456], '2026-12-20 10:00:00');
    PilotShips::count($first);
    PilotShips::count($older);

    $rows = PilotShip::query()->orderBy('character_id')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows[0]->kills)->toBe(2)
        ->and($rows[0]->last_at->toDateString())->toBe('2026-12-30')
        ->and($rows[1]->ship_type_id)->toBe(22456)
        ->and($rows[1]->losses)->toBe(1);
});

it('counts the kept kills once, and never the ones the listener counted', function (): void {
    Cache::forget('dr:pilot-ships-fill');
    makeSolarsystem(31000702);
    $at = now()->subDays(2)->toDateTimeString();
    foreach ([1, 2, 3] as $id) {
        localKill($id, 31000702, [['character_id' => 92000001, 'ship_type_id' => 12015]], [], $at)->forceFill(['created_at' => now()->subDay()])->save();
    }
    artisan('app:fill-pilot-ships')->assertSuccessful();
    localKill(4, 31000702, [['character_id' => 92000001, 'ship_type_id' => 12015]], [], $at);
    artisan('app:fill-pilot-ships')->assertSuccessful();

    expect(PilotShip::query()->value('kills'))->toBe(3);
});
