<?php

declare(strict_types=1);

use App\Enums\Permission;
use App\Jobs\MapAlerts\EvaluateAssetWatchesJob;
use App\Models\Character;
use App\Models\DiscordAccount;
use App\Models\DiscordAssetWatch;
use App\Models\Map;
use App\Models\MapAccess;
use App\Models\MapConnection;
use App\Models\MapSolarsystem;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

/**
 * 18 Dec: the app's Assets page asks (through SeAT) how far each asset system is from home,
 * the nearest exit and trade hub, and sets / clears a Discord watch per system.
 */
const ASSET_ROUTES_KEY = 'another-very-long-shared-key-for-seat-asset-routes-12345';

beforeEach(function (): void {
    config(['services.seat_bot.key' => ASSET_ROUTES_KEY, 'services.seat_bot.url' => 'https://seat.test', 'services.discord.bot_token' => 'bot-token']);
});

/** @return array{0: int, 1: int} a gate-linked pair of k-space systems */
function assetRoutesGatePair(): array
{
    /** @var array<int|string, int[]> $raw */
    $raw = json_decode(file_get_contents(resource_path('static/connections.json')), true);
    $origin = (int) array_key_first($raw);

    return [$origin, (int) $raw[$origin][0]];
}

/** @return array{0: Map, 1: User, 2: Character, 3: int, 4: int, 5: int} map, user, character, home, exit, neighbour */
function assetRoutesWorld(bool $discord = true): array
{
    [$exit, $neighbour] = assetRoutesGatePair();
    makeSolarsystem($exit, 0.4, 'eve');
    makeSolarsystem($neighbour, 0.5, 'eve');
    $home = makeSolarsystem(31000777, -1.0, 'wh');
    DB::table('solarsystems')->where('id', $home)->update(['name' => 'J145735']);
    $map = Map::factory()->create(['name' => 'Daisy']);
    $character = Character::factory()->has(MapAccess::factory(['permission' => Permission::Member])->for($map))->create();
    $user = User::factory()->create();
    $character->forceFill(['user_id' => $user->id])->save();
    if ($discord) {
        DiscordAccount::factory()->for($user)->create(['discord_user_id' => '777']);
    }
    $homeOnMap = MapSolarsystem::factory()->for($map)->create(['solarsystem_id' => $home]);
    $exitOnMap = MapSolarsystem::factory()->for($map)->create(['solarsystem_id' => $exit]);
    MapConnection::factory()->create(['map_id' => $map->id, 'from_map_solarsystem_id' => $homeOnMap->id, 'to_map_solarsystem_id' => $exitOnMap->id]);

    return [$map, $user, $character, $home, $exit, $neighbour];
}

it('tells SeAT the jumps from home, the nearest exit and trade hub for each asset system', function () {
    [, , $character, , $exit, $neighbour] = assetRoutesWorld();

    $response = getJson(route('seat-api.asset-routes', ['characters' => (string) $character->id, 'home' => 'J145735', 'systems' => "$exit,$neighbour,99"]), ['X-DR-Key' => ASSET_ROUTES_KEY])
        ->assertSuccessful()
        ->assertJsonPath('home', 'J145735')
        ->assertJsonPath('maps', ['Daisy'])
        ->assertJsonPath('discord', true)
        ->assertJsonPath("systems.$exit.from_home", 1)
        ->assertJsonPath("systems.$exit.exit.jumps", 0)
        ->assertJsonPath("systems.$neighbour.from_home", 2)
        ->assertJsonPath("systems.$neighbour.exit.jumps", 1)
        ->assertJsonPath("systems.$neighbour.wormhole", false);

    expect($response->json('systems'))->not->toHaveKey('99');
});

it('names an exit as the map does', function () {
    [$map, , $character, , $exit, $neighbour] = assetRoutesWorld();
    $ask = fn () => getJson(route('seat-api.asset-routes', ['characters' => (string) $character->id, 'home' => 'J145735', 'systems' => "$neighbour"]), ['X-DR-Key' => ASSET_ROUTES_KEY])->assertSuccessful();
    MapSolarsystem::query()->where('map_id', $map->id)->where('solarsystem_id', $exit)->sole()->update(['alias' => null]);
    $ask()->assertJsonPath("systems.$neighbour.exit.alias", null);

    MapSolarsystem::query()->where('map_id', $map->id)->where('solarsystem_id', $exit)->sole()->update(['alias' => 'B30']);
    $ask()->assertJsonPath("systems.$neighbour.exit.alias", 'B30')->assertJsonPath("systems.$neighbour.exit.id", $exit)
        ->assertJsonPath('exit_list.0.alias', 'B30')->assertJsonPath('exit_list.0.from_home', 1);

    MapSolarsystem::query()->where('map_id', $map->id)->where('solarsystem_id', $exit)->sole()->update(['alias' => 'B']);
    $ask()->assertJsonPath('exit_list.0.alias', 'Bravo');
});

it('gives no routes for characters the mapper doesn\'t know', function () {
    assetRoutesWorld();

    getJson(route('seat-api.asset-routes', ['characters' => '123', 'home' => 'J145735', 'systems' => '1']), ['X-DR-Key' => ASSET_ROUTES_KEY])
        ->assertSuccessful()
        ->assertJsonPath('maps', [])
        ->assertJsonPath('watches', []);
});

it('sets and clears a watch on one system, and DMs only about that system\'s stuff', function () {
    [$map, $user, $character, , $exit, $neighbour] = assetRoutesWorld();

    postJson(route('seat-api.asset-watch'), ['characters' => (string) $character->id, 'home' => 'J145735', 'system' => $neighbour, 'on' => true, 'max_jumps' => 3], ['X-DR-Key' => ASSET_ROUTES_KEY])
        ->assertSuccessful()
        ->assertJsonPath('watches', [['system' => $neighbour, 'max_jumps' => 3]]);
    expect(DiscordAssetWatch::query()->where('user_id', $user->id)->where('map_id', $map->id)->value('solarsystem_id'))->toBe($neighbour);

    Http::fake([
        'seat.test/devilsrage/api/discord/777/assets*' => Http::response(['systems' => [
            ['system_id' => $neighbour, 'items' => 2, 'value' => 1e8, 'ships' => []],
            ['system_id' => $exit, 'items' => 1, 'value' => 5e7, 'ships' => []],
        ]]),
        'discord.com/api/v10/users/@me/channels' => Http::response(['id' => 'dm-777']),
        'discord.com/api/v10/channels/dm-777/messages' => Http::response(['id' => 'message']),
    ]);
    $placement = MapSolarsystem::query()->where('map_id', $map->id)->where('solarsystem_id', $exit)->sole();
    app()->call([new EvaluateAssetWatchesJob($placement->id), 'handle']);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/channels/dm-777/messages')
        && str_contains((string) $request['content'], 'Assets page'));

    postJson(route('seat-api.asset-watch'), ['characters' => (string) $character->id, 'home' => 'J145735', 'system' => $neighbour, 'on' => false], ['X-DR-Key' => ASSET_ROUTES_KEY])
        ->assertSuccessful()
        ->assertJsonPath('watches', []);
    expect(DiscordAssetWatch::query()->where('user_id', $user->id)->count())->toBe(0);
});

it('asks to link Discord before a watch', function () {
    [, , $character, , , $neighbour] = assetRoutesWorld(false);

    postJson(route('seat-api.asset-watch'), ['characters' => (string) $character->id, 'home' => 'J145735', 'system' => $neighbour, 'on' => true], ['X-DR-Key' => ASSET_ROUTES_KEY])
        ->assertUnprocessable();
});

it('answers SeAT only with the shared key', function () {
    getJson(route('seat-api.asset-routes', ['characters' => '1']))->assertUnauthorized();
    postJson(route('seat-api.asset-watch'), ['system' => 1, 'on' => true], ['X-DR-Key' => 'wrong'])->assertUnauthorized();
});
