<?php

declare(strict_types=1);

use App\Enums\Permission;
use App\Models\Character;
use App\Models\Corporation;
use App\Models\IntelEntry;
use App\Models\IntelStructure;
use App\Models\Killmail;
use App\Models\Map;
use App\Models\MapAccess;
use App\Models\User;
use App\Support\StructureAge;
use App\Support\StructureScan;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\artisan;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

/**
 * 28 Dec: structure numbers (renames, new owners, age), D-scans from the watchers, the watch
 * board, whose farm a corporation is, and structures that die by themselves in the intel.
 */
function boardMember(Map $map, Permission $permission = Permission::Member): User
{
    $user = User::factory()->has(Character::factory(['name' => 'LuigiSquirrel', 'seat_main_name' => 'Tsawind'])->has(MapAccess::factory(['permission' => $permission])->for($map)))->create();
    $user->update(['preferred_character_id' => $user->characters()->value('id')]);

    return $user->fresh();
}

function structureLink(int $id, string $name, string $owner, int $type = 35833): string
{
    return sprintf('<url=showinfo:%d//%d>%s (%s)</url>', $type, $id, $name, $owner);
}

it('reads structure links in both ways EVE copies them', function (string $text, array $expected) {
    expect(StructureScan::links($text))->toBe($expected);
})->with([
    'copied from a chat line' => ['<url=showinfo:35833//1035466617946>J142631 - black hole (Free Mercenary Space Corporation)</url>', [['kind' => 'fortizar', 'eve_id' => 1035466617946, 'name' => 'J142631 - black hole', 'owner' => 'Free Mercenary Space Corporation']]],
    'copied with formatting' => ['<font size="13" color="#ffd98d00"><a href="showinfo:35835//1021628175407">J1 - Gas (The Graduates)</a></font>', [['kind' => 'athanor', 'eve_id' => 1021628175407, 'name' => 'J1 - Gas', 'owner' => 'The Graduates']]],
    'a pilot' => ['<url=showinfo:1377//95465499>Tsawind</url>', []],
    'plain text' => ['J142631 - black hole (Free Mercenary Space Corporation)', []],
]);

it('tells about when a structure was put up from its number', function () {
    expect(StructureAge::of(null))->toBeNull()
        ->and(StructureAge::of(1_047_374_115_417))->toBe(['at' => '2024-12-01', 'close' => true])
        ->and(StructureAge::of(1_028_858_195_912)['close'])->toBeFalse()
        ->and(StructureAge::of(1_028_858_195_912)['at'])->toStartWith('201');
});

it('keeps a structure through a rename and a new owner, and knows a new one under an old name', function () {
    $map = Map::factory()->create();
    actingAs(boardMember($map));
    $system = placeMapSolarsystem($map, 31000701);
    $import = fn (string $text) => postJson(route('map-solarsystems.intel.structures.import', $system), ['text' => $text]);

    postJson(route('map-solarsystems.intel.structures.store', $system), ['kind' => 'fortizar', 'name' => 'J1 - Home', 'owner' => 'OLD', 'state' => 'low_power'])->assertCreated();
    $import(structureLink(1_047_374_115_417, 'J1 - Home', 'Old Corp'))->assertOk()->assertJsonPath('news', [])->assertJsonPath('structures.0.age.at', '2024-12-01');

    $news = $import(structureLink(1_047_374_115_417, 'J1 - Farm', 'New Corp'))->assertOk()->json('news');
    $structure = IntelStructure::query()->sole();
    expect($news[0])->toContain('renamed from "J1 - Home"')->toContain('handed over from Old Corp to New Corp')
        ->and($structure->state)->toBe('low_power')
        ->and($structure->owner)->toBe('New Corp');

    $import(structureLink(1_057_000_000_000, 'J1 - Farm', 'New Corp'))->assertCreated();
    expect($structure->fresh()->state)->toBe('gone')
        ->and(IntelStructure::query()->where('eve_id', 1_057_000_000_000)->value('state'))->toBe('online');
});

it('says what came and went between two D-scans of one pilot', function () {
    $now = now();
    DB::table('categories')->insertOrIgnore([['id' => 6, 'name' => 'Ship', 'created_at' => $now, 'updated_at' => $now]]);
    DB::table('groups')->insertOrIgnore([['id' => 963, 'name' => 'Strategic Cruiser', 'category_id' => 6, 'created_at' => $now, 'updated_at' => $now], ['id' => 541, 'name' => 'Interdictor', 'category_id' => 6, 'created_at' => $now, 'updated_at' => $now]]);
    DB::table('types')->insertOrIgnore([['id' => 29990, 'name' => 'Loki', 'group_id' => 963, 'published' => true, 'created_at' => $now, 'updated_at' => $now], ['id' => 22456, 'name' => 'Sabre', 'group_id' => 541, 'published' => true, 'created_at' => $now, 'updated_at' => $now]]);
    $map = Map::factory()->create();
    actingAs(boardMember($map));
    $system = placeMapSolarsystem($map, 31000702);
    $scan = fn (string $body) => postJson(route('map-solarsystems.intel.entries.store', $system), ['kind' => 'dscan', 'pilot' => 'LuigiSquirrel', 'body' => $body]);

    $scan("29990\tA\tLoki\t2.1 AU\n29990\tB\tLoki\t2.2 AU\n6\tJ1 - Star\tSun K5 (Red Giant)\t13 AU")->assertCreated()->assertJsonPath('entry.data.ships', 2)->assertJsonPath('entry.data.change', null);
    $second = "29990\tA\tLoki\t2.1 AU\n22456\tC\tSabre\t1 AU\n30488\tP\tSisters Combat Scanner Probe\t0.5 AU";
    $scan($second)->assertCreated()
        ->assertJsonPath('entry.data.change.came', ['Sabre' => 1])
        ->assertJsonPath('entry.data.change.went', ['Loki' => 1])
        ->assertJsonPath('entry.data.combat_probes', 1);
    $scan($second)->assertOk()->assertJsonStructure(['same_since']);
    expect(IntelEntry::query()->where('kind', 'dscan')->count())->toBe(2);

    getJson(route('maps.watch-board', $map))->assertOk()->assertJsonCount(1, 'scans')->assertJsonPath('scans.0.by', 'LuigiSquirrel')->assertJsonPath('scans.0.ships', 2);
});

it('lists running timers for members only', function () {
    $map = Map::factory()->create();
    $member = boardMember($map);
    $system = placeMapSolarsystem($map, 31000703);
    makeSolarsystem(31000704);
    $make = fn (int $where, array $fields) => IntelStructure::query()->create(['map_id' => $map->id, 'solarsystem_id' => $where, 'kind' => 'fortizar', 'state' => 'hull_timer', 'seen_at' => now(), ...$fields]);
    $make(31000703, ['name' => 'On the map', 'timer_at' => now()->addDay()]);
    $make(31000704, ['name' => 'Off the map', 'timer_at' => now()->addHour()]);
    $make(31000703, ['name' => 'Long over', 'timer_at' => now()->subDay()]);

    $timers = actingAs($member)->getJson(route('maps.watch-board', $map))->assertOk()->json('timers');
    expect(array_column($timers, 'name'))->toBe(['Off the map', 'On the map'])
        ->and($timers[0]['map_solarsystem_id'])->toBeNull()
        ->and($timers[1]['map_solarsystem_id'])->toBe($system->id);

    actingAs(boardMember($map, Permission::Viewer))->getJson(route('maps.watch-board', $map))->assertForbidden();
});

it('links a farm to its group and back', function () {
    $map = Map::factory()->create();
    actingAs(boardMember($map));
    $system = placeMapSolarsystem($map, 31000705);
    $system->details->update(['occupier_alias' => 'No Vac']);

    getJson(route('map-solarsystems.intel.show', $system))->assertOk()->assertJsonPath('suggested_group', 'NoVac');
    putJson(route('maps.intel-groups.update', $map), ['member' => 'NV Holdings', 'group' => 'NoVac'])->assertOk()->assertJsonPath('groups', ['nv holdings' => 'NoVac']);
    getJson(route('map-solarsystems.intel.show', $system))->assertJsonPath('groups', ['nv holdings' => 'NoVac']);
    putJson(route('maps.intel-groups.update', $map), ['member' => 'NV Holdings', 'group' => null])->assertOk();
    expect(getJson(route('map-solarsystems.intel.show', $system))->json('groups'))->toBe([]);
});

it('marks a killed structure gone, and leaves lookalikes and ones seen since', function () {
    makeSolarsystem(31000706);
    $map = Map::factory()->create();
    $owner = (int) Corporation::factory()->create(['name' => 'Farm Corp'])->id;
    $make = fn (array $fields) => IntelStructure::query()->create(['map_id' => $map->id, 'solarsystem_id' => 31000706, 'kind' => 'fortizar', 'state' => 'hull_timer', 'seen_at' => now()->subDay(), ...$fields]);
    $dead = $make(['name' => 'Dead', 'owner' => 'Farm Corp', 'timer_at' => now()]);
    $other = $make(['name' => 'Other corp', 'owner' => 'Someone Else']);
    $seen = $make(['name' => 'Seen after', 'owner' => 'Farm Corp', 'seen_at' => now()]);
    Killmail::query()->create(['id' => 900, 'hash' => 'x', 'solarsystem_id' => 31000706, 'time' => now()->subHour(), 'data' => ['victim' => ['corporation_id' => $owner, 'ship_type_id' => 35833], 'attackers' => []], 'zkb' => []]);

    artisan('app:tidy-intel')->assertSuccessful();

    expect($dead->fresh()->state)->toBe('gone')
        ->and($dead->fresh()->timer_at)->toBeNull()
        ->and($other->fresh()->state)->toBe('hull_timer')
        ->and($seen->fresh()->state)->toBe('hull_timer')
        ->and(IntelEntry::query()->where('intel_structure_id', $dead->id)->value('body'))->toContain('destroyed');
});
