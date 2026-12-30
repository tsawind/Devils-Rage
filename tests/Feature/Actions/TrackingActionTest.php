<?php

declare(strict_types=1);

use App\Actions\MapSolarsystem\UpdateMapSolarsystemAction;
use App\Actions\Tracking\StoreTrackingAction;
use App\Data\TrackingData;
use App\Enums\ShipSize;
use App\Events\MapSolarsystems\MapSolarsystemsUpsertedEvent;
use App\Models\Map;
use App\Models\MapConnection;
use App\Models\Signature;
use Illuminate\Support\Facades\Event;

it('adds the target system and connects it when tracking a jump', function () {
    $map = Map::factory()->create();
    $origin = placeMapSolarsystem($map, 30012001);
    $targetId = makeSolarsystem(30012002);

    app(StoreTrackingAction::class)->handle(TrackingData::from([
        'from_map_solarsystem_id' => $origin->id,
        'to_solarsystem_id' => $targetId,
    ]));

    expect(MapConnection::where('map_id', $map->id)->count())->toBe(1)
        ->and($map->mapSolarsystems()->where('solarsystem_id', $targetId)->whereNotNull('position_x')->exists())->toBeTrue();
});

it('does not duplicate a connection that already exists', function () {
    $map = Map::factory()->create();
    $origin = placeMapSolarsystem($map, 30012003);
    $targetId = makeSolarsystem(30012004);

    $data = TrackingData::from([
        'from_map_solarsystem_id' => $origin->id,
        'to_solarsystem_id' => $targetId,
    ]);

    app(StoreTrackingAction::class)->handle($data);
    app(StoreTrackingAction::class)->handle($data);

    expect(MapConnection::where('map_id', $map->id)->count())->toBe(1);
});

it('assigns the alias to a tracked system and broadcasts it', function () {
    Event::fake([MapSolarsystemsUpsertedEvent::class]);

    $map = Map::factory()->create();
    $origin = placeMapSolarsystem($map, 30012005);
    $targetId = makeSolarsystem(30012006);

    app(StoreTrackingAction::class)->handle(TrackingData::from([
        'from_map_solarsystem_id' => $origin->id,
        'to_solarsystem_id' => $targetId,
        'alias' => 'C2a',
    ]));

    $target = $map->mapSolarsystems()->where('solarsystem_id', $targetId)->firstOrFail();
    expect($target->alias)->toBe('C2a');

    Event::assertDispatched(MapSolarsystemsUpsertedEvent::class, function (MapSolarsystemsUpsertedEvent $event) use ($target): bool {
        return collect($event->broadcastWith()['map_solarsystems'])
            ->contains(fn (array $system): bool => $system['id'] === $target->id && $system['alias'] === 'C2a');
    });
});

it('assigns the alias when the tracked system is already on the map without a name', function () {
    Event::fake([MapSolarsystemsUpsertedEvent::class]);

    $map = Map::factory()->create();
    $origin = placeMapSolarsystem($map, 30012007);
    $target = placeMapSolarsystem($map, 30012008, 300, 300);
    // Patch 39: a named system keeps its name (a loop); only an unnamed one takes the hole's.
    $target->update(['alias' => null]);

    app(StoreTrackingAction::class)->handle(TrackingData::from([
        'from_map_solarsystem_id' => $origin->id,
        'to_solarsystem_id' => $target->solarsystem_id,
        'alias' => 'STATIC',
    ]));

    expect($target->fresh()->alias)->toBe('STATIC');

    Event::assertDispatched(MapSolarsystemsUpsertedEvent::class, function (MapSolarsystemsUpsertedEvent $event) use ($target): bool {
        return collect($event->broadcastWith()['map_solarsystems'])
            ->contains(fn (array $system): bool => $system['id'] === $target->id && $system['alias'] === 'STATIC');
    });
});

it('updates the alias and occupier of a tracked system afterwards', function () {
    Event::fake([MapSolarsystemsUpsertedEvent::class]);

    $map = Map::factory()->create();
    $origin = placeMapSolarsystem($map, 30012011);
    $targetId = makeSolarsystem(30012012);

    app(StoreTrackingAction::class)->handle(TrackingData::from([
        'from_map_solarsystem_id' => $origin->id,
        'to_solarsystem_id' => $targetId,
        'alias' => 'C3',
    ]));

    $target = $map->mapSolarsystems()->where('solarsystem_id', $targetId)->firstOrFail();

    app(UpdateMapSolarsystemAction::class)->handle($target, [
        'alias' => 'STAGING',
        'occupier_alias' => 'Lazerhawks',
    ]);

    $target = $target->fresh()->loadMissing('details');
    expect($target->alias)->toBe('STAGING')
        ->and($target->details->occupier_alias)->toBe('Lazerhawks');

    Event::assertDispatched(MapSolarsystemsUpsertedEvent::class, function (MapSolarsystemsUpsertedEvent $event) use ($target): bool {
        return collect($event->broadcastWith()['map_solarsystems'])
            ->contains(fn (array $system): bool => $system['id'] === $target->id
                && $system['alias'] === 'STAGING'
                && $system['occupier_alias'] === 'Lazerhawks');
    });
});

it('applies an explicitly chosen ship size to the tracked connection', function () {
    $map = Map::factory()->create();
    $origin = placeMapSolarsystem($map, 30012005);
    $targetId = makeSolarsystem(30012006);

    app(StoreTrackingAction::class)->handle(TrackingData::from([
        'from_map_solarsystem_id' => $origin->id,
        'to_solarsystem_id' => $targetId,
        'ship_size' => 'frigate',
    ]));

    expect(MapConnection::where('map_id', $map->id)->value('ship_size'))->toBe(ShipSize::Frigate);
});

it('falls back to the signature ship size when none is chosen explicitly', function () {
    $map = Map::factory()->create();
    $origin = placeMapSolarsystem($map, 30012007);
    $targetId = makeSolarsystem(30012008);

    $signature = Signature::create([
        'map_solarsystem_id' => $origin->id,
        'signature_id' => 'ABC-123',
        'ship_size' => 'medium',
    ]);

    app(StoreTrackingAction::class)->handle(TrackingData::from([
        'from_map_solarsystem_id' => $origin->id,
        'to_solarsystem_id' => $targetId,
        'signature_id' => $signature->id,
    ]));

    expect(MapConnection::where('map_id', $map->id)->value('ship_size'))->toBe(ShipSize::Medium);
});

it('prefers the explicit ship size over the signature ship size', function () {
    $map = Map::factory()->create();
    $origin = placeMapSolarsystem($map, 30012009);
    $targetId = makeSolarsystem(30012010);

    $signature = Signature::create([
        'map_solarsystem_id' => $origin->id,
        'signature_id' => 'DEF-456',
        'ship_size' => 'medium',
    ]);

    app(StoreTrackingAction::class)->handle(TrackingData::from([
        'from_map_solarsystem_id' => $origin->id,
        'to_solarsystem_id' => $targetId,
        'signature_id' => $signature->id,
        'ship_size' => 'xlarge',
    ]));

    expect(MapConnection::where('map_id', $map->id)->value('ship_size'))->toBe(ShipSize::ExtraLarge);
});

it('locks the connection ship size to the signature wormhole type', function () {
    $map = Map::factory()->create();
    $origin = placeMapSolarsystem($map, 30012011);
    $targetId = makeSolarsystem(30012012);

    $wormhole = makeWormhole();

    $signature = Signature::create([
        'map_solarsystem_id' => $origin->id,
        'signature_id' => 'GHI-789',
        'wormhole_id' => $wormhole->id,
    ]);

    app(StoreTrackingAction::class)->handle(TrackingData::from([
        'from_map_solarsystem_id' => $origin->id,
        'to_solarsystem_id' => $targetId,
        'signature_id' => $signature->id,
        'ship_size' => 'frigate',
    ]));

    expect(MapConnection::where('map_id', $map->id)->value('ship_size'))->toBe(ShipSize::ExtraLarge);
});

it('patch 37: a jump through a frigate K162 counts as a frigate hole and types the far side when only one type fits', function () {
    $map = Map::factory()->create();
    $origin = placeMapSolarsystem($map, 31000951);
    $targetId = makeSolarsystem(31000952, -1.0);
    App\Models\WormholeSystem::query()->forceCreate(['id' => 31000951, 'class' => '5']);
    App\Models\WormholeSystem::query()->forceCreate(['id' => 31000952, 'class' => '5']);
    makeWormhole('C008', 5_000_000, 'c5');
    makeWormhole('H296', 2_000_000_000, 'c5');

    $k162Frigate = App\Models\SignatureType::query()->where('signature', 'K162')->where('extra', 'frigate')->firstOrFail();
    $signature = Signature::create([
        'map_solarsystem_id' => $origin->id,
        'signature_id' => 'FRG-162',
        'signature_category_id' => $k162Frigate->signature_category_id,
        'signature_type_id' => $k162Frigate->id,
    ]);

    app(StoreTrackingAction::class)->handle(TrackingData::from([
        'from_map_solarsystem_id' => $origin->id,
        'to_solarsystem_id' => $targetId,
        'signature_id' => $signature->id,
    ]));

    $connection = MapConnection::where('map_id', $map->id)->firstOrFail();
    $farSide = Signature::query()
        ->where('map_connection_id', $connection->id)
        ->where('map_solarsystem_id', '!=', $origin->id)
        ->with('signatureType')
        ->first();

    expect($connection->fresh()->ship_size)->toBe(ShipSize::Frigate)
        ->and($farSide?->signatureType?->signature?->value)->toBe('C008');
});

it('patch 37: a jump through a K162 leaves the far side alone when no known type fits', function () {
    $map = Map::factory()->create();
    $origin = placeMapSolarsystem($map, 31000953);
    $targetId = makeSolarsystem(31000954, -1.0);
    App\Models\WormholeSystem::query()->forceCreate(['id' => 31000953, 'class' => '5']);
    App\Models\WormholeSystem::query()->forceCreate(['id' => 31000954, 'class' => '5']);
    makeWormhole('H900', 375_000_000, 'c5');

    $k162 = App\Models\SignatureType::query()->where('signature', 'K162')->whereNull('extra')->where('target_class', '5')->first()
        ?? App\Models\SignatureType::query()->where('signature', 'K162')->whereNull('extra')->firstOrFail();
    $signature = Signature::create([
        'map_solarsystem_id' => $origin->id,
        'signature_id' => 'BIG-162',
        'signature_category_id' => $k162->signature_category_id,
        'signature_type_id' => $k162->id,
    ]);

    app(StoreTrackingAction::class)->handle(TrackingData::from([
        'from_map_solarsystem_id' => $origin->id,
        'to_solarsystem_id' => $targetId,
        'signature_id' => $signature->id,
    ]));

    $connection = MapConnection::where('map_id', $map->id)->firstOrFail();
    expect(Signature::query()
        ->where('map_connection_id', $connection->id)
        ->where('map_solarsystem_id', '!=', $origin->id)
        ->whereNotNull('signature_type_id')
        ->exists())->toBeFalse();
});

it('patch 37: a cleared system with nothing remembered beyond it takes the jumped hole\'s name', function () {
    $map = Map::factory()->create();
    $origin = placeMapSolarsystem($map, 31000961);
    $old = placeMapSolarsystem($map, 31000962, 300, 300);
    $old->forceFill(['alias' => 'ALPHA~1917', 'hidden_at' => now()->subHours(2), 'memory_links' => null])->save();
    $oldStatic = Signature::create(['map_solarsystem_id' => $old->id, 'signature_id' => 'OLD-001', 'alias' => 'A0~1917']);
    $typed = Signature::create(['map_solarsystem_id' => $old->id, 'signature_id' => 'GAS-001', 'alias' => 'Gas']);

    app(StoreTrackingAction::class)->handle(TrackingData::from([
        'from_map_solarsystem_id' => $origin->id,
        'to_solarsystem_id' => 31000962,
        'alias' => 'A',
    ]));

    expect($old->fresh()->alias)->toBe('A')
        ->and($old->fresh()->hidden_at)->toBeNull()
        ->and($oldStatic->fresh()->alias)->toBeNull()
        ->and($typed->fresh()->alias)->toBe('Gas');
});

it('30 Dec: a second hole to a system that is linked already gets a pipe of its own', function () {
    $map = Map::factory()->create();
    $a000 = placeMapSolarsystem($map, 31012101);
    $a000->update(['alias' => 'A000']);
    $targetId = makeSolarsystem(30012102);
    $static = Signature::factory()->create(['map_solarsystem_id' => $a000->id, 'signature_id' => 'UEF-512', 'alias' => 'A0000', 'is_static' => true]);
    $loop = Signature::factory()->create(['map_solarsystem_id' => $a000->id, 'signature_id' => 'LYT-995', 'alias' => 'A0003']);
    $jump = fn (?Signature $hole) => app(StoreTrackingAction::class)->handle(TrackingData::from([
        'from_map_solarsystem_id' => $a000->id,
        'to_solarsystem_id' => $targetId,
        'signature_id' => $hole?->id,
        'alias' => $hole?->alias,
    ]));

    $jump($static);
    $jump($loop);

    $target = $map->mapSolarsystems()->where('solarsystem_id', $targetId)->sole();
    $first = $static->refresh()->map_connection_id;
    $second = $loop->refresh()->map_connection_id;
    expect(MapConnection::query()->where('map_id', $map->id)->count())->toBe(2)
        ->and($first)->not->toBeNull()
        ->and($second)->not->toBeNull()->not->toBe($first)
        // It keeps its name; the second hole's number floats.
        ->and($target->alias)->toBe('A0000')
        ->and($loop->alias)->toBe('A0003');

    // Again, or without a hole: nothing new.
    $jump($loop);
    $jump($static);
    $jump(null);
    expect(MapConnection::query()->where('map_id', $map->id)->count())->toBe(2)
        ->and($loop->refresh()->map_connection_id)->toBe($second);

    // Both were put on one pipe by hand: linking it as a second hole takes it off again.
    MapConnection::query()->whereKey($second)->delete();
    Signature::query()->whereKey($loop->id)->exists() ?: $loop = Signature::factory()->create(['map_solarsystem_id' => $a000->id, 'signature_id' => 'LYT-995', 'alias' => 'A0003']);
    $loop->update(['map_connection_id' => $first]);
    $jump($loop);
    expect($loop->refresh()->map_connection_id)->not->toBe($first)
        ->and($static->refresh()->map_connection_id)->toBe($first);
});

it('30 Dec: a pipe jumped without a signature takes the hole, no second pipe', function () {
    $map = Map::factory()->create();
    $origin = placeMapSolarsystem($map, 31012103);
    $targetId = makeSolarsystem(30012104);
    $hole = Signature::factory()->create(['map_solarsystem_id' => $origin->id, 'signature_id' => 'ABC-123']);
    $data = ['from_map_solarsystem_id' => $origin->id, 'to_solarsystem_id' => $targetId];

    app(StoreTrackingAction::class)->handle(TrackingData::from($data));
    app(StoreTrackingAction::class)->handle(TrackingData::from([...$data, 'signature_id' => $hole->id]));

    expect(MapConnection::query()->where('map_id', $map->id)->count())->toBe(1)
        ->and($hole->refresh()->map_connection_id)->not->toBeNull();
});
