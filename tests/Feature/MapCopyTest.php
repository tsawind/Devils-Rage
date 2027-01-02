<?php

declare(strict_types=1);

use App\Enums\Permission;
use App\Models\Character;
use App\Models\Map;
use App\Models\MapAccess;
use App\Models\MapConnection;
use App\Models\MapConnectionJump;
use App\Models\MapSolarsystem;
use App\Models\Signature;
use App\Models\User;
use App\Support\MapCopy;
use App\Support\MapCopyChanges;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

function copyUser(Map $map, Permission $permission): User
{
    $user = User::factory()->has(Character::factory()->has(MapAccess::factory(['permission' => $permission])->for($map)))->create();
    $user->forceFill(['preferred_character_id' => $user->characters()->value('id')])->save();

    return $user->refresh();
}

/** @return array{map: Map, home: MapSolarsystem, alpha: MapSolarsystem, hole: MapConnection, signature: Signature} */
function copiedMap(): array
{
    Storage::fake();
    $map = Map::factory()->create(['share_token' => 'secret-token']);
    $home = placeMapSolarsystem($map, 31000406);
    $alpha = placeMapSolarsystem($map, 31000407);
    $hole = MapConnection::factory()->create(['map_id' => $map->id, 'from_map_solarsystem_id' => $home->id, 'to_map_solarsystem_id' => $alpha->id, 'mass_status' => 'fresh']);
    $signature = Signature::factory()->create(['map_solarsystem_id' => $home->id, 'signature_id' => 'ABC-123', 'map_connection_id' => $hole->id]);

    return ['map' => $map, 'home' => $home, 'alpha' => $alpha, 'hole' => $hole, 'signature' => $signature];
}

/** The copy as the app carries it: through JSON. */
function carried(array $data): array
{
    return json_decode(json_encode($data, JSON_THROW_ON_ERROR), true);
}

it('gives members the whole map and viewers nothing', function () {
    ['map' => $map] = copiedMap();

    actingAs(copyUser($map, Permission::Viewer));
    getJson(route('maps.copy.show', $map))->assertForbidden();
    postJson(route('maps.copy.take-in', $map), ['at' => now()->toIso8601String()])->assertForbidden();

    actingAs(copyUser($map, Permission::Member));
    $answer = getJson(route('maps.copy.show', $map))->assertSuccessful()
        ->assertJsonCount(2, 'rows.map_solarsystems')
        ->assertJsonCount(1, 'rows.signatures')
        ->assertJsonMissingPath('map.share_token');
    expect($answer->getContent())->not->toContain('secret-token');
    getJson(route('maps.copy.show', ['map' => $map, 'have' => $answer->json('looks')]))->assertSuccessful()->assertExactJson(['same' => true]);
});

it('puts the same map on the PC, and again over an older copy', function () {
    ['map' => $map, 'home' => $home, 'hole' => $hole, 'signature' => $signature] = copiedMap();
    $copy = carried(MapCopy::of($map));
    $owner = Character::factory()->create();
    DB::table('maps')->delete();

    MapCopy::take($copy, (int) $owner->id);
    expect(MapSolarsystem::query()->find($home->id))->not->toBeNull()
        ->and(Signature::query()->find($signature->id)?->map_connection_id)->toBe($hole->id)
        ->and(MapCopy::changedHere($map->id))->toBeFalse();

    MapCopy::take($copy, (int) $owner->id);
    expect(MapSolarsystem::query()->count())->toBe(2)->and(Signature::query()->count())->toBe(1);

    $this->travel(5)->seconds();
    Signature::query()->find($signature->id)->update(['signature_id' => 'XYZ-999']);
    expect(MapCopy::changedHere($map->id))->toBeTrue();
});

it('leaves out what this PC does not know', function () {
    ['map' => $map] = copiedMap();
    $copy = carried(MapCopy::of($map));
    foreach (['map_solarsystem_details', 'map_solarsystems'] as $table) {
        $copy['rows'][$table][1]['solarsystem_id'] = 39999999;
    }
    DB::table('maps')->delete();

    MapCopy::take($copy, (int) Character::factory()->create()->id);

    expect(MapSolarsystem::query()->count())->toBe(1)
        ->and(MapConnection::query()->count())->toBe(0)
        ->and(Signature::query()->first()->map_connection_id)->toBeNull();
});

it('brings back what was done on the PC, and never over what the corp changed', function () {
    ['map' => $map, 'home' => $home, 'alpha' => $alpha, 'hole' => $hole, 'signature' => $signature] = copiedMap();
    $second = Signature::factory()->create(['map_solarsystem_id' => $home->id, 'signature_id' => 'DEL-001', 'map_connection_id' => null]);
    $third = Signature::factory()->create(['map_solarsystem_id' => $home->id, 'signature_id' => 'DEL-002', 'map_connection_id' => null]);
    makeSolarsystem(31000408);
    $member = copyUser($map, Permission::Member);
    $this->travel(5)->seconds();
    MapCopy::take(carried(MapCopy::of($map)), Character::query()->firstOrFail()->id);
    $corp = collect(array_keys(MapCopy::TABLES))->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->get()->map(fn (object $row): array => (array) $row)->all()]);
    $this->travel(5)->seconds();

    // On the PC: a new system behind Alpha, a renamed Alpha, a typed hole, two signatures gone.
    $new = placeMapSolarsystem($map, 31000408);
    MapConnection::factory()->create(['map_id' => $map->id, 'from_map_solarsystem_id' => $alpha->id, 'to_map_solarsystem_id' => $new->id]);
    Signature::factory()->create(['map_solarsystem_id' => $new->id, 'signature_id' => 'NEW-777', 'map_connection_id' => null]);
    MapConnectionJump::factory()->create(['map_id' => $map->id, 'map_connection_id' => $hole->id, 'from_solarsystem_id' => 31000406, 'to_solarsystem_id' => 31000407]);
    $alpha->update(['alias' => 'From the PC']);
    $hole->update(['mass_status' => 'critical']);
    $second->delete();
    $third->delete();
    $changes = carried(MapCopyChanges::here($map->id));

    // Back on the corp's mapper, where somebody else typed the hole and touched one signature.
    foreach (array_reverse(array_keys(MapCopy::TABLES)) as $table) {
        DB::table($table)->delete();
    }
    foreach ($corp as $table => $rows) {
        DB::table($table)->insert($rows);
    }
    $this->travel(5)->seconds();
    MapConnection::query()->find($hole->id)->update(['mass_status' => 'reduced']);
    Signature::query()->find($third->id)->update(['raw_type_name' => 'somebody scanned it']);

    actingAs($member);
    postJson(route('maps.copy.take-in', $map), $changes)->assertSuccessful()->assertJson(['removed' => 1]);

    $placed = MapSolarsystem::query()->where('map_id', $map->id)->where('solarsystem_id', 31000408)->firstOrFail();
    expect(MapSolarsystem::query()->find($alpha->id)->alias)->toBe('From the PC')
        ->and(MapConnection::query()->find($hole->id)->mass_status->value)->toBe('reduced')
        ->and(MapConnection::query()->where('to_map_solarsystem_id', $placed->id)->where('from_map_solarsystem_id', $alpha->id)->exists())->toBeTrue()
        ->and(Signature::query()->where('map_solarsystem_id', $placed->id)->value('signature_id'))->toBe('NEW-777')
        ->and(Signature::query()->find($second->id))->toBeNull()
        ->and(Signature::query()->find($third->id))->not->toBeNull()
        ->and(MapConnectionJump::query()->count())->toBe(1);

    // Sent twice (the answer got lost): nothing doubles.
    postJson(route('maps.copy.take-in', $map), $changes)->assertSuccessful()->assertJson(['added' => 0]);
    expect(MapSolarsystem::query()->count())->toBe(3)->and(MapConnectionJump::query()->count())->toBe(1);
});
