<?php

declare(strict_types=1);

use App\Events\Characters\CharacterStatusUpdatedEvent;
use App\Events\Characters\UserCharacterStatusUpdatedEvent;
use App\Jobs\Characters\UpdateCharacterLocation;
use App\Models\Category;
use App\Models\Character;
use App\Models\CharacterStatus;
use App\Models\EsiScope as EsiScopeModel;
use App\Models\EsiToken;
use App\Models\Group;
use App\Models\Map;
use App\Models\MapUserSetting;
use App\Models\Type;
use App\Models\User;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use NicolasKion\Esi\Connector;
use NicolasKion\Esi\DTO\EsiResult;
use NicolasKion\Esi\DTO\Location;
use NicolasKion\Esi\DTO\Ship;
use NicolasKion\Esi\Enums\EsiScope;
use NicolasKion\Esi\Esi;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

/**
 * Patch 46: the desktop app reports a jump it read in EVE's Local chat log.
 *
 * @return array{user: User, character: Character, status: CharacterStatus}
 */
function appLocationSetup(int $from = 31000401): array
{
    makeSolarsystem($from);
    Category::query()->firstOrCreate(['id' => 6], ['name' => 'Ship']);
    Group::query()->firstOrCreate(['id' => 25], ['name' => 'Frigate', 'category_id' => 6]);
    Type::query()->firstOrCreate(['id' => 587], ['name' => 'Rifter', 'group_id' => 25, 'mass' => 1_067_000]);
    $user = User::factory()->create();
    $character = Character::factory()->create(['user_id' => $user->id]);
    $status = CharacterStatus::query()->create([
        'character_id' => $character->id,
        'solarsystem_id' => $from,
        'is_online' => true,
    ]);

    return ['user' => $user, 'character' => $character, 'status' => $status];
}

it('moves your character to the system the app read in the chat log', function () {
    ['user' => $user, 'character' => $character, 'status' => $status] = appLocationSetup();
    makeSolarsystem(31000402);
    actingAs($user);

    postJson(route('app.location.store'), ['character_id' => $character->id, 'solarsystem' => 'Test System 31000402'])
        ->assertSuccessful()
        ->assertJson(['moved' => true]);

    $status->refresh();
    expect($status->solarsystem_id)->toBe(31000402)
        ->and($status->app_location_at)->not->toBeNull()
        ->and((bool) $status->is_online)->toBeTrue();
});

it('tells the maps and the owner about an app jump straight away, without waiting for ESI', function () {
    Event::fake([CharacterStatusUpdatedEvent::class, UserCharacterStatusUpdatedEvent::class]);
    ['user' => $user, 'character' => $character, 'status' => $status] = appLocationSetup();
    makeSolarsystem(31000402);
    $map = Map::factory()->create();
    MapUserSetting::query()->create(['map_id' => $map->id, 'user_id' => $user->id, 'tracking_allowed' => true]);
    actingAs($user);

    postJson(route('app.location.store'), ['character_id' => $character->id, 'solarsystem' => 'Test System 31000402'])
        ->assertSuccessful();

    Event::assertDispatched(CharacterStatusUpdatedEvent::class, fn (CharacterStatusUpdatedEvent $event) => $event->map_id === $map->id);
    Event::assertDispatched(UserCharacterStatusUpdatedEvent::class);
    expect($status->refresh()->event_queued_at)->toBeNull();
});

it('broadcasts nothing when the app reports the system the character is already in', function () {
    Event::fake([CharacterStatusUpdatedEvent::class, UserCharacterStatusUpdatedEvent::class]);
    ['user' => $user, 'character' => $character] = appLocationSetup();
    actingAs($user);

    postJson(route('app.location.store'), ['character_id' => $character->id, 'solarsystem' => 'Test System 31000401'])
        ->assertSuccessful();

    Event::assertNotDispatched(CharacterStatusUpdatedEvent::class);
});

it('leaves a character where it is when the app reports the same system', function () {
    ['user' => $user, 'character' => $character, 'status' => $status] = appLocationSetup();
    actingAs($user);

    postJson(route('app.location.store'), ['character_id' => $character->id, 'solarsystem' => 'Test System 31000401'])
        ->assertSuccessful()
        ->assertJson(['moved' => false]);

    expect($status->refresh()->solarsystem_id)->toBe(31000401);
});

it('does not move someone else\'s character', function () {
    ['status' => $status] = appLocationSetup();
    makeSolarsystem(31000402);
    actingAs(User::factory()->create());

    postJson(route('app.location.store'), ['character_id' => $status->character_id, 'solarsystem' => 'Test System 31000402'])
        ->assertJsonValidationErrors('character_id');

    expect($status->refresh()->solarsystem_id)->toBe(31000401);
});

it('refuses a system name that does not exist', function () {
    ['user' => $user, 'character' => $character] = appLocationSetup();
    actingAs($user);

    postJson(route('app.location.store'), ['character_id' => $character->id, 'solarsystem' => 'Nowhere'])
        ->assertJsonValidationErrors('solarsystem');
});

it('does not let a slower ESI answer move the character back right after an app report', function () {
    ['user' => $user, 'character' => $character, 'status' => $status] = appLocationSetup();
    makeSolarsystem(31000402);
    actingAs($user);
    postJson(route('app.location.store'), ['character_id' => $character->id, 'solarsystem' => 'Test System 31000402'])->assertSuccessful();

    $esi = test()->mock(Esi::class);
    $esi->shouldReceive('getLocation')->andReturn(new EsiResult(data: new Location(solar_system_id: 31000401)));
    $esi->shouldReceive('getShip')->andReturn(new EsiResult(data: new Ship(ship_type_id: 587, ship_item_id: 9001, ship_name: 'Rifter')));

    UpdateCharacterLocation::dispatchSync($status->id);

    expect($status->refresh()->solarsystem_id)->toBe(31000402);
});

it('lets ESI correct the system once the app report is old', function () {
    ['user' => $user, 'character' => $character, 'status' => $status] = appLocationSetup();
    makeSolarsystem(31000402);
    actingAs($user);
    postJson(route('app.location.store'), ['character_id' => $character->id, 'solarsystem' => 'Test System 31000402'])->assertSuccessful();
    $status->refresh()->update(['app_location_at' => now()->subMinute()]);

    $esi = test()->mock(Esi::class);
    $esi->shouldReceive('getLocation')->andReturn(new EsiResult(data: new Location(solar_system_id: 31000401)));
    $esi->shouldReceive('getShip')->andReturn(new EsiResult(data: new Ship(ship_type_id: 587, ship_item_id: 9001, ship_name: 'Rifter')));

    UpdateCharacterLocation::dispatchSync($status->id);

    expect($status->refresh()->solarsystem_id)->toBe(31000401);
});

it('says when the mapper has no EVE login to show that pilot with', function () {
    ['user' => $user, 'character' => $character] = appLocationSetup();
    makeSolarsystem(31000402);
    actingAs($user);
    $report = fn () => postJson(route('app.location.store'), ['character_id' => $character->id, 'solarsystem' => 'Test System 31000402'])->assertSuccessful();

    $report()->assertJson(['moved' => true, 'login' => false]);

    $token = EsiToken::query()->create(['character_id' => $character->id, 'character_owner_hash' => 'hash', 'access_token' => 'access', 'refresh_token' => 'refresh', 'expires_at' => now()->addMinutes(20)]);
    foreach ([EsiScope::ReadLocations, EsiScope::ReadShip] as $scope) {
        $token->esiScopes()->attach(EsiScopeModel::query()->firstOrCreate(['name' => $scope->value])->id);
    }
    $report()->assertJson(['login' => false]);
    $token->esiScopes()->attach(EsiScopeModel::query()->firstOrCreate(['name' => EsiScope::ReadOnlineStatus->value])->id);
    $report()->assertJson(['login' => true]);
});

it('keeps a login that EVE only could not renew just now, and drops one it refuses', function (int $status, bool $stays) {
    ['character' => $character] = appLocationSetup();
    EsiToken::query()->create(['character_id' => $character->id, 'character_owner_hash' => 'hash', 'access_token' => 'access', 'refresh_token' => 'refresh-'.$status, 'expires_at' => now()->subMinutes(20)]);
    Sleep::fake();
    Http::fake(['login.eveonline.com/*' => Http::response(['error' => 'x'], $status)]);

    // The package renews a login that ran out before it asks anything.
    new Connector($character->refresh()->esiTokens()->first());

    expect(EsiToken::query()->where('character_id', $character->id)->exists())->toBe($stays);
})->with([
    'server trouble' => [503, true],
    'too many requests' => [429, true],
    'revoked' => [400, false],
]);
