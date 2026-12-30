<?php

declare(strict_types=1);

use App\Models\Character;
use App\Models\EsiScope;
use App\Models\EsiToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use NicolasKion\Esi\DTO\EsiError;
use NicolasKion\Esi\DTO\EsiResult;
use NicolasKion\Esi\Enums\EsiScope as EsiScopeName;
use NicolasKion\Esi\Esi;

use function Pest\Laravel\postJson;

/**
 * 29 Dec: "set desto" on the app's Assets page: SeAT asks for the signed-in member's characters.
 */
const ASSET_WAYPOINT_KEY = 'another-very-long-shared-key-for-seat-asset-waypoints-123';

beforeEach(function (): void {
    config(['services.seat_bot.key' => ASSET_WAYPOINT_KEY]);
    makeSolarsystem(30009101);
    makeSolarsystem(30009102);
});

function waypointPilot(User $user, string $name, bool $online = true, bool $allowed = true): Character
{
    $character = Character::factory()->create(['user_id' => $user->id, 'name' => $name]);
    DB::table('character_statuses')->updateOrInsert(['character_id' => $character->id], ['solarsystem_id' => 30009101, 'is_online' => $online, 'created_at' => now(), 'updated_at' => now()]);
    if ($allowed) {
        $token = EsiToken::query()->create(['character_id' => $character->id, 'character_owner_hash' => 'hash', 'access_token' => 'access', 'refresh_token' => 'refresh', 'expires_at' => now()->addMinutes(20)]);
        $token->esiScopes()->attach(EsiScope::query()->firstOrCreate(['name' => EsiScopeName::WriteWaypoint->value])->id);
    }

    return $character;
}

/** @param  list<Character>  $mine */
function askWaypoint(array $mine, array $fields = [], string $key = ASSET_WAYPOINT_KEY): TestResponse
{
    return postJson(route('seat-api.asset-waypoint'), ['characters' => implode(',', array_map(fn (Character $c): int => (int) $c->id, $mine)), ...$fields], ['X-DR-Key' => $key]);
}

it('says who is online and may, and only of the member asking', function () {
    $user = User::factory()->create();
    $mine = [waypointPilot($user, 'Hauler', online: false), waypointPilot($user, 'Luigi'), waypointPilot($user, 'No permission', allowed: false)];
    $stranger = waypointPilot(User::factory()->create(), 'Stranger');

    $pilots = askWaypoint([...$mine, $stranger])->assertOk()->json('pilots');
    expect(array_column($pilots, 'name'))->toBe(['Hauler', 'Luigi', 'No permission'])
        ->and(array_column($pilots, 'online'))->toBe([false, true, true])
        ->and(array_column($pilots, 'allowed'))->toBe([true, true, false])
        ->and($pilots[1]['system'])->toBe('Test System 30009101');

    askWaypoint($mine, key: 'wrong')->assertUnauthorized();
});

it('sets the destination and the way back for those picked who are online', function () {
    $user = User::factory()->create();
    [$offline, $luigi, $marsella] = [waypointPilot($user, 'Hauler', online: false), waypointPilot($user, 'Luigi'), waypointPilot($user, 'Marsella')];
    $calls = [];
    $this->mock(Esi::class)->shouldReceive('setWaypoint')->andReturnUsing(function (Character $character, int $destination_id, bool $add_to_beginning, bool $clear_other_waypoints) use (&$calls): EsiResult {
        $calls[] = [$character->name, $destination_id, $clear_other_waypoints];

        return new EsiResult(data: null);
    });

    askWaypoint([$offline, $luigi, $marsella], ['pilots' => [$offline->id, $luigi->id], 'systems' => [30009102, 30009101]])->assertOk()
        ->assertJsonPath('set', ['Luigi'])
        ->assertJsonPath('message', 'Test System 30009102, then Test System 30009101 set for Luigi.');
    expect($calls)->toBe([['Luigi', 30009102, true], ['Luigi', 30009101, false]]);

    $calls = [];
    askWaypoint([$luigi], ['pilots' => [$luigi->id], 'systems' => [30009102], 'add' => true])->assertOk();
    expect($calls)->toBe([['Luigi', 30009102, false]]);
});

it('says so when nobody can, or EVE refuses', function () {
    $user = User::factory()->create();
    [$offline, $luigi] = [waypointPilot($user, 'Hauler', online: false), waypointPilot($user, 'Luigi')];
    $esi = $this->mock(Esi::class);
    askWaypoint([$offline, $luigi], ['pilots' => [$offline->id], 'systems' => [30009102]])->assertUnprocessable();
    askWaypoint([$luigi], ['pilots' => [$luigi->id], 'systems' => [39999999]])->assertUnprocessable();

    $esi->shouldReceive('setWaypoint')->once()->andReturn(EsiResult::fromError(new EsiError(403, '{"error":"no"}')));
    askWaypoint([$luigi], ['pilots' => [$luigi->id], 'systems' => [30009102, 30009101]])->assertOk()
        ->assertJsonPath('failed', ['Luigi'])
        ->assertJsonPath('message', "EVE didn't take it for Luigi.");
});
