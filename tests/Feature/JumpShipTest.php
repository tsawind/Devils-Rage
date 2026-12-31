<?php

declare(strict_types=1);

use App\Actions\MapConnections\DeleteMapConnectionJumpAction;
use App\Actions\MapConnections\RecordMapConnectionJumpAction;
use App\Enums\MassStatus;
use App\Jobs\Characters\SettleJumpShip;
use App\Models\Category;
use App\Models\Character;
use App\Models\CharacterStatus;
use App\Models\Group;
use App\Models\Map;
use App\Models\MapConnection;
use App\Models\MapConnectionJump;
use App\Models\MapUserSetting;
use App\Models\Type;
use App\Models\Wormhole;
use Illuminate\Support\Facades\Queue;
use NicolasKion\Esi\DTO\EsiError;
use NicolasKion\Esi\DTO\EsiResult;
use NicolasKion\Esi\DTO\Ship;
use NicolasKion\Esi\Esi;

/**
 * 31 Dec: three Naglfars were logged through a U574 (375M a jump): the ships EVE had last told the
 * mapper about, not the ones that jumped.
 */
beforeEach(function (): void {
    Queue::fake();
    Category::query()->firstOrCreate(['id' => 6], ['name' => 'Ship']);
    Group::query()->firstOrCreate(['id' => 485], ['name' => 'Dreadnought', 'category_id' => 6]);
    Group::query()->firstOrCreate(['id' => 900], ['name' => 'Marauder', 'category_id' => 6]);
    Type::query()->firstOrCreate(['id' => 73787], ['name' => 'Naglfar Fleet Issue', 'group_id' => 485, 'mass' => 1_260_000_000]);
    Type::query()->firstOrCreate(['id' => 28665], ['name' => 'Vargur', 'group_id' => 900, 'mass' => 120_000_000]);
    $type = Wormhole::query()->create(['name' => 'U574', 'total_mass' => 3_300_000_000, 'maximum_jump_mass' => 375_000_000, 'maximum_lifetime' => 1440, 'leads_to' => 'c6', 'signature_strength' => 0]);

    $this->character = Character::factory()->create();
    $this->status = CharacterStatus::query()->create(['character_id' => $this->character->id, 'solarsystem_id' => null, 'is_online' => true, 'ship_type_id' => 73787, 'ship_item_id' => 1, 'ship_name' => 'Parked dread']);
    $this->map = Map::factory()->create();
    MapUserSetting::query()->create(['map_id' => $this->map->id, 'user_id' => $this->character->user_id, 'tracking_allowed' => true, 'is_tracking' => true]);
    $from = placeMapSolarsystem($this->map, 31000821);
    $to = placeMapSolarsystem($this->map, 31000822, 300, 300);
    $this->hole = MapConnection::factory()->create(['map_id' => $this->map->id, 'from_map_solarsystem_id' => $from->id, 'to_map_solarsystem_id' => $to->id, 'wormhole_id' => $type->id, 'mass_status' => MassStatus::Fresh]);
});

function dreadLogged(Character $character, bool $justRead = false): MapConnectionJump
{
    app(RecordMapConnectionJumpAction::class)->handle((int) $character->id, 31000821, 31000822, 73787, 'Parked dread', $justRead);

    return MapConnectionJump::query()->latest('id')->firstOrFail();
}

function eveSaysShip(?int $type): void
{
    $answer = $type === null ? new EsiResult(error: new EsiError(500, 'unavailable')) : new EsiResult(data: new Ship(ship_type_id: $type, ship_item_id: 2, ship_name: 'Lootbus'));
    test()->mock(Esi::class)->shouldReceive('getShip')->andReturn($answer);
}

function settle(MapConnectionJump $jump): void
{
    app()->call([new SettleJumpShip($jump->id), 'handle']);
}

it('does not log a ship that cannot fit, and fills in the one it was', function () {
    $jump = dreadLogged($this->character);

    expect($jump->ship_type_id)->toBeNull()->and($jump->mass)->toBe(0)
        ->and($this->hole->refresh()->should_have_rolled)->toBeFalse();
    Queue::assertPushed(SettleJumpShip::class, fn (SettleJumpShip $job): bool => $job->jumpId === $jump->id);

    eveSaysShip(28665);
    settle($jump);

    expect($jump->refresh()->ship_type_id)->toBe(28665)
        ->and($jump->mass)->toBe(120_000_000)
        ->and($this->status->refresh()->ship_type_id)->toBe(28665);
});

it('corrects a ship that fits but was swapped before the jump', function () {
    $this->hole->update(['wormhole_id' => null]);
    $jump = dreadLogged($this->character);
    expect($jump->mass)->toBe(1_260_000_000);

    eveSaysShip(28665);
    settle($jump);

    expect($jump->refresh()->mass)->toBe(120_000_000);
});

it('believes EVE when the ship is too big for the type the hole was given', function () {
    $jump = dreadLogged($this->character);
    eveSaysShip(73787);
    settle($jump);

    expect($jump->refresh()->ship_type_id)->toBe(73787)->and($jump->mass)->toBe(1_260_000_000)
        ->and(dreadLogged($this->character, true)->mass)->toBe(1_260_000_000);
});

it('leaves the jump alone when EVE does not answer, it was changed by hand, or it is long ago', function (Closure $change, ?int $eve) {
    $jump = dreadLogged($this->character);
    $change($jump);
    eveSaysShip($eve);
    settle($jump);

    expect($jump->refresh()->ship_type_id)->toBeNull();
})->with([
    'no answer' => [fn (MapConnectionJump $jump) => null, null],
    'by hand' => [fn (MapConnectionJump $jump) => $jump->forceFill(['edited_by_name' => 'Tsawind'])->save(), 28665],
    'long ago' => [fn (MapConnectionJump $jump) => $jump->forceFill(['created_at' => now()->subMinutes(5)])->save(), 28665],
]);

it('takes back what the log proved when the jumps behind it go', function () {
    Pest\Laravel\actingAs($this->character->user);
    $jumps = collect(range(1, 3))->map(fn (): MapConnectionJump => dreadLogged($this->character, true));
    expect($this->hole->refresh()->should_have_rolled)->toBeTrue()->and($this->hole->mass_status)->toBe(MassStatus::Critical)
        // Reduced, then critical, both by the log: nobody set it by hand.
        ->and($this->hole->mass_status_from_log)->toBeTrue()->and($this->hole->mass_status_set_by_name)->toBeNull();

    app(DeleteMapConnectionJumpAction::class)->handle($jumps[0]);
    expect($this->hole->refresh()->should_have_rolled)->toBeFalse()->and($this->hole->mass_status)->toBe(MassStatus::Reduced);

    app(DeleteMapConnectionJumpAction::class)->handle($jumps[1]);
    expect($this->hole->refresh()->mass_status)->toBe(MassStatus::Fresh);
});

it('keeps a status someone set by hand', function () {
    $this->hole->update(['mass_status' => MassStatus::Critical]);
    $jump = dreadLogged($this->character, true);
    app(DeleteMapConnectionJumpAction::class)->handle($jump);

    expect($this->hole->refresh()->mass_status)->toBe(MassStatus::Critical);
});
