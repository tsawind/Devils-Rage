<?php

declare(strict_types=1);

use App\Models\Character;
use App\Models\EsiScope;
use App\Models\EsiToken;
use App\Models\Map;
use App\Models\User;
use NicolasKion\Esi\DTO\EsiError;
use NicolasKion\Esi\DTO\EsiResult;
use NicolasKion\Esi\Enums\EsiScope as EsiScopeName;
use NicolasKion\Esi\Esi;

use function Pest\Laravel\actingAs;

/**
 * 6 Dec: every open mapper window reads the fleet; one answer per person serves them all for a
 * short while, so EVE is asked once and the per-person limit isn't reached.
 */
function fleetReader(): User
{
    $user = User::factory()->create();
    $character = Character::factory()->create(['user_id' => $user->id]);
    $token = EsiToken::query()->create([
        'character_id' => $character->id,
        'character_owner_hash' => 'hash',
        'access_token' => 'access',
        'refresh_token' => 'refresh',
        'expires_at' => now()->addMinutes(20),
    ]);
    $token->esiScopes()->attach(EsiScope::query()->firstOrCreate(['name' => EsiScopeName::ReadFleet->value])->id);

    return $user->refresh();
}

it('asks EVE once when several mapper windows read the fleet at the same time', function () {
    $map = Map::factory()->create(['is_public' => true]);
    $user = fleetReader();

    $esi = $this->mock(Esi::class);
    $esi->shouldReceive('getCharacterFleet')->once()->andReturn(EsiResult::fromError(new EsiError(404, '{"error":"Character is not in a fleet"}')));

    foreach (range(1, 5) as $window) {
        actingAs($user)->getJson(route('maps.fleet.show', $map))->assertSuccessful()->assertJson(['status' => 'no_fleet']);
    }
});

it('reads the fleet again once the short wait is over', function () {
    $map = Map::factory()->create(['is_public' => true]);
    $user = fleetReader();
    $this->mock(Esi::class)->shouldReceive('getCharacterFleet')->twice()->andReturn(EsiResult::fromError(new EsiError(404, '{"error":"Character is not in a fleet"}')));

    actingAs($user)->getJson(route('maps.fleet.show', $map))->assertJson(['status' => 'no_fleet']);
    $this->travel(20)->seconds();
    actingAs($user)->getJson(route('maps.fleet.show', $map))->assertJson(['status' => 'no_fleet']);
});

it('lets one person read the fleet well past the old 30 a minute', function () {
    $map = Map::factory()->create(['is_public' => true]);
    $user = User::factory()->create();

    foreach (range(1, 40) as $look) {
        actingAs($user)->getJson(route('maps.fleet.show', $map))->assertSuccessful();
    }
});
