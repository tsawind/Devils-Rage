<?php

declare(strict_types=1);

use App\Actions\MapRageRoll\NewStaticAction;
use App\Enums\Permission;
use App\Models\Character;
use App\Models\Map;
use App\Models\MapAccess;
use App\Models\MapConnection;
use App\Models\MapRallyPing;
use App\Models\MapSolarsystem;
use App\Models\MapUserSetting;
use App\Models\MapWebhook;
use App\Models\Signature;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

use function Pest\Laravel\actingAs;

function rageRoller(Map $map, Permission $permission): User
{
    return User::factory()
        ->has(Character::factory()->has(MapAccess::factory(['permission' => $permission])->for($map)))
        ->create();
}

beforeEach(function () {
    Cache::flush();
    Http::fake(['discord.com/*' => Http::response(null, 204)]);
});

it('patch 35: a member starts a rage roll with an @here ping, targets and a rage scanning session', function () {
    $map = Map::factory()->create();
    $daisy = makeSolarsystem(31000005);
    $target = makeSolarsystem(31000006);
    $webhook = MapWebhook::factory()->for($map)->create();
    actingAs(rageRoller($map, Permission::Member));

    $this->post(route('maps.rage-roll.store', $map), [
        'solarsystem_id' => $daisy,
        'map_webhook_id' => $webhook->id,
        'mention' => 'here',
        'static_text' => 'V753 → C6 (Alpha, ZGB)',
        'kspace_text' => 'Bravo → Tama (lowsec), 2 jumps',
        'note' => 'need a HIC',
        'targets' => ['Test System 31000006'],
        'scanning' => true,
    ])->assertRedirect()->assertSessionHasNoErrors();

    Http::assertSent(function (Request $request): bool {
        $embed = $request['embeds'][0];
        $names = array_column($embed['fields'], 'name');

        return $request['content'] === '@here'
            && str_starts_with($embed['title'], '⚡ RAGE ROLL')
            && str_ends_with($embed['title'], '+ RAGE SCANNING')
            && in_array('⚔ Rage Scanning session', $names, true)
            && in_array('Static', $names, true)
            && in_array('Nearest k-space', $names, true)
            && in_array('Rolling for', $names, true)
            && in_array('Note', $names, true);
    });

    $map->refresh();
    expect($map->rage_roll_solarsystem_id)->toBe($daisy)
        ->and($map->rage_roll_targets)->toBe([$target])
        ->and($map->rage_roll_scanning)->toBeTrue()
        ->and($map->rageRollState()['targets'][0]['name'])->toBe('Test System 31000006')
        ->and(MapRallyPing::query()->where('kind', 'rage_roll')->count())->toBe(1);
});

it('patch 35: starting without a channel sends no ping', function () {
    $map = Map::factory()->create();
    actingAs(rageRoller($map, Permission::Member));

    $this->post(route('maps.rage-roll.store', $map), ['solarsystem_id' => makeSolarsystem(31000005)])
        ->assertRedirect()->assertSessionHasNoErrors();

    Http::assertNothingSent();
    expect($map->refresh()->rage_roll_solarsystem_id)->toBe(31000005);
});

it('patch 35: one rage roll ping every two minutes', function () {
    $map = Map::factory()->create();
    $webhook = MapWebhook::factory()->for($map)->create();
    actingAs(rageRoller($map, Permission::Member));
    $data = ['solarsystem_id' => makeSolarsystem(31000005), 'map_webhook_id' => $webhook->id, 'mention' => 'none'];

    $this->post(route('maps.rage-roll.store', $map), $data)->assertSessionHasNoErrors();
    $this->post(route('maps.rage-roll.store', $map), $data)->assertSessionHasErrors('map_webhook_id');
});

it('patch 35: unknown targets are refused', function () {
    $map = Map::factory()->create();
    actingAs(rageRoller($map, Permission::Member));

    $this->post(route('maps.rage-roll.store', $map), [
        'solarsystem_id' => makeSolarsystem(31000005),
        'targets' => ['J999999'],
    ])->assertSessionHasErrors('targets');

    expect($map->refresh()->rage_roll_solarsystem_id)->toBeNull();
});

it('patch 35: viewers cannot start a rage roll', function () {
    $map = Map::factory()->create();
    actingAs(rageRoller($map, Permission::Viewer));

    $this->post(route('maps.rage-roll.store', $map), ['solarsystem_id' => makeSolarsystem(31000005)])->assertForbidden();
});

it('patch 35: stopping ends the roll and turns speed-only rage scanning off for everyone', function () {
    $map = Map::factory()->create();
    $map->update(['rage_roll_solarsystem_id' => makeSolarsystem(31000005), 'rage_roll_started_at' => now(), 'rage_roll_scanning' => true]);
    $roller = rageRoller($map, Permission::Member);
    $speedOnly = MapUserSetting::query()->create(['map_id' => $map->id, 'user_id' => User::factory()->create()->id, 'combat_mode' => true, 'combat_color' => null]);
    $chainWorker = MapUserSetting::query()->create(['map_id' => $map->id, 'user_id' => User::factory()->create()->id, 'combat_mode' => true, 'combat_color' => 'red']);
    actingAs($roller);

    $this->delete(route('maps.rage-roll.destroy', $map))->assertRedirect();

    $map->refresh();
    expect($map->rage_roll_solarsystem_id)->toBeNull()
        ->and($map->rage_roll_scanning)->toBeFalse()
        ->and($speedOnly->refresh()->combat_mode)->toBeFalse()
        ->and($chainWorker->refresh()->combat_mode)->toBeTrue();
});

it('patch 35: targets can be changed while rolling', function () {
    $map = Map::factory()->create();
    $map->update(['rage_roll_solarsystem_id' => makeSolarsystem(31000005), 'rage_roll_started_at' => now()]);
    $target = makeSolarsystem(31000007);
    actingAs(rageRoller($map, Permission::Member));

    $this->put(route('maps.rage-roll.targets', $map), ['targets' => ['Test System 31000007']])->assertSessionHasNoErrors();

    expect($map->refresh()->rage_roll_targets)->toBe([$target]);
});

it('patch 35: New Alpha stamps the old chain, frees the name and makes the new signature the static', function () {
    $map = Map::factory()->create();
    $daisy = MapSolarsystem::factory()->for($map)->create(['solarsystem_id' => makeSolarsystem(31000005), 'alias' => 'Daisy']);
    $alpha = MapSolarsystem::factory()->for($map)->create(['solarsystem_id' => makeSolarsystem(31000006), 'alias' => 'A', 'created_at' => '2026-10-07 19:58:12']);
    $a1 = MapSolarsystem::factory()->for($map)->create(['solarsystem_id' => makeSolarsystem(31000007), 'alias' => 'A1']);
    $bravo = MapSolarsystem::factory()->for($map)->create(['solarsystem_id' => makeSolarsystem(31000008), 'alias' => 'B']);
    $connection = MapConnection::factory()->create(['map_id' => $map->id, 'from_map_solarsystem_id' => $daisy->id, 'to_map_solarsystem_id' => $alpha->id]);
    $old = Signature::factory()->create(['map_solarsystem_id' => $daisy->id, 'signature_id' => 'ZGB-111', 'alias' => 'A', 'is_static' => true, 'map_connection_id' => $connection->id]);
    $locked = Signature::factory()->create(['map_solarsystem_id' => $a1->id, 'signature_id' => 'QRS-222', 'alias' => 'A12']);
    $new = Signature::factory()->create(['map_solarsystem_id' => $daisy->id, 'signature_id' => 'XYZ-333']);
    actingAs(rageRoller($map, Permission::Member));

    $this->post(route('maps.rage-roll.new-static', $map), ['old_signature_id' => $old->id, 'signature_id' => $new->id])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect($alpha->refresh()->alias)->toBe('A~1958')
        ->and($a1->refresh()->alias)->toBe('A1~1958')
        ->and($bravo->refresh()->alias)->toBe('B')
        ->and($daisy->refresh()->alias)->toBe('Daisy')
        ->and($locked->refresh()->alias)->toBe('A12~1958')
        ->and(Signature::query()->find($old->id))->toBeNull()
        ->and(MapConnection::query()->find($connection->id))->toBeNull()
        ->and($new->refresh()->is_static)->toBeTrue()
        ->and($new->alias)->toBe('A');
});

it('patch 35: New Alpha stamps the old chain even when its pipe was never tied to the signature (no second Alpha)', function () {
    $map = Map::factory()->create();
    $daisy = MapSolarsystem::factory()->for($map)->create(['solarsystem_id' => makeSolarsystem(31000005), 'alias' => 'Daisy']);
    $alpha = MapSolarsystem::factory()->for($map)->create(['solarsystem_id' => makeSolarsystem(31000006), 'alias' => 'A', 'pinned' => false, 'created_at' => '2026-10-07 19:58:12']);
    $a1 = MapSolarsystem::factory()->for($map)->create(['solarsystem_id' => makeSolarsystem(31000007), 'alias' => 'A1', 'pinned' => false]);
    $pipe = MapConnection::factory()->create(['map_id' => $map->id, 'from_map_solarsystem_id' => $daisy->id, 'to_map_solarsystem_id' => $alpha->id]);
    $old = Signature::factory()->create(['map_solarsystem_id' => $daisy->id, 'signature_id' => 'ZGB-111', 'alias' => 'A', 'is_static' => true, 'map_connection_id' => null]);
    $new = Signature::factory()->create(['map_solarsystem_id' => $daisy->id, 'signature_id' => 'XYZ-333']);
    actingAs(rageRoller($map, Permission::Member));

    $this->post(route('maps.rage-roll.new-static', $map), ['old_signature_id' => $old->id, 'signature_id' => $new->id])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect($alpha->refresh()->alias)->toBe('A~1958')
        ->and($a1->refresh()->alias)->toBe('A1~1958')
        ->and($new->refresh()->alias)->toBe('A')
        ->and(MapSolarsystem::query()->where('map_id', $map->id)->where('alias', 'A')->count())->toBe(0)
        ->and(MapConnection::query()->find($pipe->id))->toBeNull();
});

it('patch 35: chain membership by name', function (string $alias, string $base, bool $expected) {
    expect(NewStaticAction::isInChain($alias, $base))->toBe($expected);
})->with([
    'the static itself' => ['A', 'A', true],
    'down the chain' => ['A101', 'A', true],
    'another of home\'s holes' => ['B', 'A', false],
    'home\'s own name' => ['Daisy', 'D', false],
    'already stamped' => ['A1~1958', 'A', false],
    'a side chain static' => ['Z01', 'Z0', true],
    'a sibling of the static' => ['Z1', 'Z0', false],
]);

it('patch 57: the collapsing pilot starts the roll timer from their jump time', function () {
    $this->freezeTime();
    $map = Map::factory()->create();
    $map->update(['rage_roll_solarsystem_id' => makeSolarsystem(31000005), 'rage_roll_started_at' => now()]);
    actingAs(rageRoller($map, Permission::Member));

    $this->post(route('maps.rage-roll.collapsed', $map), [
        'at' => now()->subSeconds(3)->toIso8601String(),
        'character_name' => 'LuigiSquirrel',
    ])->assertRedirect()->assertSessionHasNoErrors();

    $map->refresh();
    expect($map->rage_roll_collapsed_at?->toIso8601String())->toBe(now()->subSeconds(3)->toIso8601String())
        ->and($map->rage_roll_collapsed_by)->toBe('LuigiSquirrel')
        ->and($map->rageRollState())->toMatchArray(['collapsed_at' => now()->subSeconds(3)->toIso8601String(), 'collapsed_by' => 'LuigiSquirrel']);
});

it('patch 57: a collapse time that is in the future or too old counts as now', function (int $offsetSeconds) {
    $this->freezeTime();
    $map = Map::factory()->create();
    $map->update(['rage_roll_solarsystem_id' => makeSolarsystem(31000005), 'rage_roll_started_at' => now()]);
    $user = rageRoller($map, Permission::Member);
    actingAs($user);

    $this->post(route('maps.rage-roll.collapsed', $map), ['at' => now()->addSeconds($offsetSeconds)->toIso8601String()])
        ->assertSessionHasNoErrors();

    expect($map->refresh()->rage_roll_collapsed_at?->toIso8601String())->toBe(now()->toIso8601String());
})->with([
    'in the future' => 30,
    'five minutes ago' => -300,
]);

it('patch 57: a collapse needs a roll going on and someone who can map', function () {
    $map = Map::factory()->create();
    actingAs(rageRoller($map, Permission::Member));
    $this->post(route('maps.rage-roll.collapsed', $map))->assertSessionHasErrors('at');

    $map->update(['rage_roll_solarsystem_id' => makeSolarsystem(31000005), 'rage_roll_started_at' => now()]);
    actingAs(rageRoller($map, Permission::Viewer));
    $this->post(route('maps.rage-roll.collapsed', $map))->assertForbidden();

    expect($map->refresh()->rage_roll_collapsed_at)->toBeNull();
});

it('patch 57: ending the roll clears the timer', function () {
    $map = Map::factory()->create();
    $map->update(['rage_roll_solarsystem_id' => makeSolarsystem(31000005), 'rage_roll_started_at' => now(), 'rage_roll_collapsed_at' => now(), 'rage_roll_collapsed_by' => 'LuigiSquirrel']);
    actingAs(rageRoller($map, Permission::Member));

    $this->delete(route('maps.rage-roll.destroy', $map))->assertRedirect();

    expect($map->refresh()->rage_roll_collapsed_at)->toBeNull()
        ->and($map->rage_roll_collapsed_by)->toBeNull();
});

it('the collapse removes the old static and its chain, and the new static takes its name', function () {
    $map = Map::factory()->create();
    $daisy = MapSolarsystem::factory()->for($map)->create(['solarsystem_id' => makeSolarsystem(31000005), 'alias' => 'Daisy']);
    $alpha = MapSolarsystem::factory()->for($map)->create(['solarsystem_id' => makeSolarsystem(31000006), 'alias' => 'A', 'pinned' => false, 'created_at' => '2026-10-07 19:58:12']);
    $a1 = MapSolarsystem::factory()->for($map)->create(['solarsystem_id' => makeSolarsystem(31000007), 'alias' => 'A1', 'pinned' => false]);
    $pipe = MapConnection::factory()->create(['map_id' => $map->id, 'from_map_solarsystem_id' => $daisy->id, 'to_map_solarsystem_id' => $alpha->id]);
    MapConnection::factory()->create(['map_id' => $map->id, 'from_map_solarsystem_id' => $alpha->id, 'to_map_solarsystem_id' => $a1->id]);
    $old = Signature::factory()->create(['map_solarsystem_id' => $daisy->id, 'signature_id' => 'ZGB-111', 'alias' => 'A', 'is_static' => true, 'map_connection_id' => $pipe->id, 'wormhole_id' => makeWormhole('V753')->id]);
    $map->update(['rage_roll_solarsystem_id' => 31000005, 'rage_roll_started_at' => now()]);
    actingAs(rageRoller($map, Permission::Member));

    $this->post(route('maps.rage-roll.collapsed', $map), ['character_name' => 'LuigiSquirrel', 'from_solarsystem_id' => 31000006])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect($alpha->refresh()->alias)->toBe('A~1958')
        ->and($a1->refresh()->alias)->toBe('A1~1958')
        ->and(MapConnection::query()->find($pipe->id))->toBeNull()
        ->and(Signature::query()->find($old->id))->toBeNull()
        ->and($map->refresh()->rageRollState()['old_static'])->toBe(['alias' => 'A', 'signature_id' => 'ZGB-111'])
        ->and($map->rage_roll_collapsed_at)->not->toBeNull();

    $new = Signature::factory()->create(['map_solarsystem_id' => $daisy->id, 'signature_id' => 'XYZ-333', 'wormhole_id' => null]);
    $this->post(route('maps.rage-roll.new-static', $map), ['signature_id' => $new->id])->assertSessionHasNoErrors();

    expect($new->refresh()->alias)->toBe('A')
        ->and($new->is_static)->toBeTrue()
        ->and($new->wormhole_id)->toBe($old->wormhole_id)
        ->and($alpha->refresh()->alias)->toBe('A~1958')
        ->and($map->refresh()->rage_roll_old_static)->toBeNull();
});

it('the collapse removes a static nobody jumped on the map', function (?int $from) {
    $map = Map::factory()->create();
    $daisy = MapSolarsystem::factory()->for($map)->create(['solarsystem_id' => makeSolarsystem(31000005), 'alias' => 'Daisy']);
    $old = Signature::factory()->create(['map_solarsystem_id' => $daisy->id, 'signature_id' => 'CKD-864', 'alias' => 'A', 'is_static' => true, 'map_connection_id' => null]);
    $other = Signature::factory()->create(['map_solarsystem_id' => $daisy->id, 'signature_id' => 'CRW-640', 'is_static' => false]);
    $map->update(['rage_roll_solarsystem_id' => 31000005, 'rage_roll_started_at' => now()]);
    actingAs(rageRoller($map, Permission::Member));

    $this->post(route('maps.rage-roll.collapsed', $map), ['from_solarsystem_id' => $from])->assertSessionHasNoErrors();

    expect(Signature::query()->find($old->id))->toBeNull()
        ->and(Signature::query()->find($other->id))->not->toBeNull()
        ->and($map->refresh()->rage_roll_old_static['alias'] ?? null)->toBe('A');
})->with(['no pilot named' => [null], 'from a system not on the map' => [31000099]]);

it('leaves both statics alone when it cannot tell which one collapsed', function () {
    $map = Map::factory()->create();
    $daisy = MapSolarsystem::factory()->for($map)->create(['solarsystem_id' => makeSolarsystem(31000005), 'alias' => 'Daisy']);
    foreach (['AAA-111', 'BBB-222'] as $id) {
        Signature::factory()->create(['map_solarsystem_id' => $daisy->id, 'signature_id' => $id, 'is_static' => true, 'map_connection_id' => null]);
    }
    $map->update(['rage_roll_solarsystem_id' => 31000005, 'rage_roll_started_at' => now()]);
    actingAs(rageRoller($map, Permission::Member));

    $this->post(route('maps.rage-roll.collapsed', $map))->assertSessionHasNoErrors();

    expect(Signature::query()->where('map_solarsystem_id', $daisy->id)->count())->toBe(2)
        ->and($map->refresh()->rage_roll_old_static)->toBeNull();
});

it('a second report of the same collapse keeps the remembered name', function () {
    $map = Map::factory()->create();
    $daisy = MapSolarsystem::factory()->for($map)->create(['solarsystem_id' => makeSolarsystem(31000005), 'alias' => 'Daisy']);
    Signature::factory()->create(['map_solarsystem_id' => $daisy->id, 'signature_id' => 'CKD-864', 'alias' => 'A', 'is_static' => true, 'map_connection_id' => null]);
    $map->update(['rage_roll_solarsystem_id' => 31000005, 'rage_roll_started_at' => now()]);
    actingAs(rageRoller($map, Permission::Member));

    $this->post(route('maps.rage-roll.collapsed', $map));
    $this->post(route('maps.rage-roll.collapsed', $map))->assertSessionHasNoErrors();
    expect($map->refresh()->rage_roll_old_static['alias'] ?? null)->toBe('A');

    $this->delete(route('maps.rage-roll.destroy', $map));
    expect($map->refresh()->rage_roll_old_static)->toBeNull();
});

it('patch 57: coming back through a wandering hole removes nothing', function () {
    $map = Map::factory()->create();
    $daisy = MapSolarsystem::factory()->for($map)->create(['solarsystem_id' => makeSolarsystem(31000005), 'alias' => 'Daisy']);
    $wanderer = MapSolarsystem::factory()->for($map)->create(['solarsystem_id' => makeSolarsystem(31000006), 'alias' => 'W1']);
    $pipe = MapConnection::factory()->create(['map_id' => $map->id, 'from_map_solarsystem_id' => $daisy->id, 'to_map_solarsystem_id' => $wanderer->id]);
    Signature::factory()->create(['map_solarsystem_id' => $daisy->id, 'signature_id' => 'QQQ-111', 'alias' => 'W1', 'is_static' => false, 'map_connection_id' => $pipe->id]);
    $map->update(['rage_roll_solarsystem_id' => 31000005, 'rage_roll_started_at' => now()]);
    actingAs(rageRoller($map, Permission::Member));

    $this->post(route('maps.rage-roll.collapsed', $map), ['from_solarsystem_id' => 31000006])->assertSessionHasNoErrors();

    expect(MapConnection::query()->find($pipe->id))->not->toBeNull()
        ->and($wanderer->refresh()->alias)->toBe('W1')
        ->and($map->refresh()->rage_roll_collapsed_at)->not->toBeNull();
});

it('patch 57: the new static gets the system\'s only static type when the old one had none', function () {
    $map = Map::factory()->create();
    $daisy = MapSolarsystem::factory()->for($map)->create(['solarsystem_id' => makeSolarsystem(31000005), 'alias' => 'Daisy']);
    App\Models\WormholeSystem::query()->create(['id' => 31000005]);
    $v753 = makeWormhole('V753', 1_000_000_000, 'c6');
    App\Models\WormholeStatic::query()->create(['wormhole_system_id' => 31000005, 'wormhole_id' => $v753->id]);
    App\Models\SignatureType::query()->firstOrCreate(['signature' => 'V753'], [
        'name' => 'V753 - C6',
        'signature_category_id' => App\Models\SignatureCategory::query()->where('code', 'wormhole')->value('id'),
    ]);
    $typeId = App\Models\SignatureType::query()->where('signature', 'V753')->value('id');
    $old = Signature::factory()->create(['map_solarsystem_id' => $daisy->id, 'signature_id' => 'ZGB-111', 'alias' => 'A', 'is_static' => true, 'wormhole_id' => null, 'signature_type_id' => null]);
    $new = Signature::factory()->create(['map_solarsystem_id' => $daisy->id, 'signature_id' => 'SGO-278', 'wormhole_id' => null, 'signature_type_id' => null]);
    actingAs(rageRoller($map, Permission::Member));

    $this->post(route('maps.rage-roll.new-static', $map), ['old_signature_id' => $old->id, 'signature_id' => $new->id])->assertSessionHasNoErrors();

    expect($new->refresh()->wormhole_id)->toBe($v753->id)
        ->and($new->signature_type_id)->toBe($typeId)
        ->and($new->alias)->toBe('A');
});
