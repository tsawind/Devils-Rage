<?php

declare(strict_types=1);

use App\Models\Character;
use App\Models\CharacterStatus;
use App\Models\EsiScope as EsiScopeModel;
use App\Models\EsiToken;
use App\Models\Map;
use App\Models\MapAccess;
use App\Models\User;
use App\Support\AppPresence;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use NicolasKion\Esi\Enums\EsiScope;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\artisan;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

const LOCAL_KEY = '0123456789abcdef0123456789abcdef';

function onThisPc(): void
{
    config(['local.enabled' => true, 'local.key' => LOCAL_KEY, 'app.url' => 'http://127.0.0.1']);
    Illuminate\Support\Facades\URL::forceRootUrl('http://127.0.0.1');
    Route::middleware('web')->group(base_path('routes/local.php'));
}

it('opens the map for whoever has the key, without any login', function () {
    onThisPc();
    makeSolarsystem(31000401);
    test()->withHeaders(['X-Local-Key' => LOCAL_KEY]);
    postJson('http://127.0.0.1/local/pilots', ['pilots' => [['id' => 2112000001, 'name' => 'Some Pilot'], ['id' => 2112000002, 'name' => 'Alt Pilot']], 'main' => 2112000002])
        ->assertSuccessful()->assertJson(['pilots' => 2]);
    postJson('http://127.0.0.1/local/report', ['locations' => [['id' => 2112000001, 'system' => 'Test System 31000401']], 'open' => ['some pilot']])
        ->assertSuccessful()->assertJson(['moved' => 1]);

    get('http://127.0.0.1/local/enter?key='.LOCAL_KEY)->assertRedirect();
    $map = Map::query()->firstOrFail();
    expect(auth()->user()->active_character->name)->toBe('Alt Pilot');
    get(route('maps.show', $map))->assertInertia(fn (AssertableInertia $page) => $page
        ->component('maps/ShowMap')
        ->where('map_characters.0.name', 'Some Pilot')
        ->where('map_characters.0.status.solarsystem_id', 31000401)
        ->where('map_characters.0.status.from_app', true)
        ->where('missing_scopes', []));
});

it('answers nobody else', function () {
    onThisPc();
    get('http://127.0.0.1/local/enter?key=wrong')->assertForbidden();
    postJson('http://127.0.0.1/local/pilots', ['pilots' => [['id' => 1, 'name' => 'x']]])->assertForbidden();
    get('http://evil.example/local/enter?key='.LOCAL_KEY)->assertForbidden();
    test()->withServerVariables(['REMOTE_ADDR' => '192.168.1.20']);
    get('http://127.0.0.1/local/enter?key='.LOCAL_KEY)->assertForbidden();
});

it('has no such doors on the server', function () {
    get('/local/enter?key='.LOCAL_KEY)->assertNotFound();
});

it('shows a pilot whose client the app sees, also without an EVE login, until the app stops saying so', function () {
    $user = User::factory()->create();
    $pilot = Character::factory()->create(['user_id' => $user->id, 'name' => 'Dagwar Test']);
    $other = Character::factory()->create(['user_id' => $user->id, 'name' => 'Logged In']);
    $token = EsiToken::query()->create(['character_id' => $other->id, 'character_owner_hash' => 'hash', 'access_token' => 'a', 'refresh_token' => 'r', 'expires_at' => now()->addMinutes(20)]);
    foreach ([EsiScope::ReadLocations, EsiScope::ReadShip, EsiScope::ReadOnlineStatus] as $scope) {
        $token->esiScopes()->attach(EsiScopeModel::query()->firstOrCreate(['name' => $scope->value])->id);
    }
    foreach ([$pilot, $other] as $character) {
        CharacterStatus::query()->create(['character_id' => $character->id, 'solarsystem_id' => makeSolarsystem(31000402), 'is_online' => false]);
    }
    $map = Map::factory()->create();
    MapAccess::factory()->for($map)->create(['accessible_type' => Character::class, 'accessible_id' => $pilot->id, 'permission' => 'manager', 'is_owner' => true]);
    $user->mapUserSettings()->create(['map_id' => $map->id, 'tracking_allowed' => true]);
    actingAs($user);
    $shown = fn (): array => collect(get(route('maps.show', $map))->assertSuccessful()->viewData('page')['props']['map_characters'])->pluck('name')->all();

    expect($shown())->toBe([]);
    postJson(route('app.chat-logs.store'), ['characters' => [['name' => 'DAGWAR test', 'logging' => true], ['name' => 'Logged In', 'logging' => true]]])->assertSuccessful();
    // EVE itself says whether the one with a login is online.
    expect($shown())->toBe(['Dagwar Test']);

    artisan('app:get-online-character-locations');
    expect($shown())->toBe(['Dagwar Test']);

    $this->travel(AppPresence::MINUTES + 1)->minutes();
    AppPresence::expire();
    expect($shown())->toBe([])->and(CharacterStatus::query()->where('character_id', $pilot->id)->value('app_seen_at'))->toBeNull();
});
