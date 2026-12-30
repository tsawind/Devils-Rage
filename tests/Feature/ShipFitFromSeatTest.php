<?php

declare(strict_types=1);

use App\Enums\Permission;
use App\Models\Attribute;
use App\Models\Category;
use App\Models\Character;
use App\Models\Group;
use App\Models\Map;
use App\Models\MapAccess;
use App\Models\ShipProfile;
use App\Models\Type;
use App\Models\TypeAttribute;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travel;

/**
 * 30 Dec: Tsa's whole fleet read "hull only": the mapper now asks our SeAT plugin for the one ship.
 */
function fitWorld(): array
{
    config(['services.seat_bot.url' => 'https://seat.test', 'services.seat_bot.key' => str_repeat('k', 40)]);
    Category::query()->firstOrCreate(['id' => 6], ['name' => 'Ship']);
    Category::query()->firstOrCreate(['id' => 7], ['name' => 'Module']);
    Group::query()->firstOrCreate(['id' => 894], ['name' => 'Heavy Interdiction Cruiser', 'category_id' => 6]);
    Group::query()->firstOrCreate(['id' => 46], ['name' => 'Propulsion Module', 'category_id' => 7]);
    Group::query()->firstOrCreate(['id' => 1308], ['name' => 'Rig Anchor', 'category_id' => 7]);
    Type::query()->create(['id' => 12017, 'name' => 'Devoter', 'group_id' => 894, 'mass' => 16_200_000]);
    Type::query()->create(['id' => 6005, 'name' => '100MN Y-S8 Compact Afterburner', 'group_id' => 46, 'mass' => 0]);
    Type::query()->create(['id' => 34306, 'name' => 'Medium Higgs Anchor I', 'group_id' => 1308, 'mass' => 0]);
    Attribute::query()->firstOrCreate(['id' => 796], ['name' => 'massAddition', 'display_name' => 'Mass Addition', 'description' => '']);
    TypeAttribute::query()->create(['type_id' => 6005, 'attribute_id' => 796, 'value' => 50_000_000]);

    $map = Map::factory()->create();
    $user = User::factory()->has(Character::factory()->has(MapAccess::factory(['permission' => Permission::Member])->for($map)))->create();

    return [$user, $map];
}

const HIGGS_FIT = [['type_id' => 34306, 'flag' => 'RigSlot0'], ['type_id' => 6005, 'flag' => 'MedSlot1']];

it('reads one ship from SeAT, and asks again soon while SeAT has not seen it', function () {
    [$user, $map] = fitWorld();
    $answers = [['fit' => null], ['fit' => ['found' => 'ship', 'modules' => HIGGS_FIT]]];
    Http::fake(['https://seat.test/devilsrage/api/ship-fit/77/12017*' => function () use (&$answers) {
        return Http::response(array_shift($answers) ?? ['fit' => null]);
    }]);
    $ask = fn () => actingAs($user)->postJson(route('maps.ship-profiles.refresh', $map), ['members' => [['character_id' => 77, 'ship_type_id' => 12017]]])->assertOk();

    $ask()->assertJsonPath('profiles.0.source', 'hull');
    $ask();
    Http::assertSentCount(1);

    travel(4)->minutes();
    $ask()->assertJsonPath('profiles.0.source', 'seat')->assertJsonPath('profiles.0.higgs', true)
        ->assertJsonPath('profiles.0.cold_mass', 32_400_000)->assertJsonPath('profiles.0.hot_mass', 132_400_000);
    travel(30)->minutes();
    $ask();
    Http::assertSentCount(2);
});

it('keeps the fit it read from a ship when SeAT cannot tell for a while', function () {
    [$user, $map] = fitWorld();
    App\Models\CharacterStatus::query()->updateOrCreate(['character_id' => $user->characters()->value('id')], ['ship_type_id' => 12017, 'ship_item_id' => 555, 'is_online' => true]);
    $id = (int) $user->characters()->value('id');
    ShipProfile::query()->create(['character_id' => $id, 'ship_type_id' => 12017, 'ship_item_id' => 555, 'cold_mass' => 32_400_000, 'hot_mass' => 132_400_000, 'higgs' => true, 'source' => 'seat']);
    Http::fake(['https://seat.test/*' => Http::response('', 503)]);

    actingAs($user)->postJson(route('maps.ship-profiles.refresh', $map), ['members' => [['character_id' => $id, 'ship_type_id' => 12017]]])->assertOk()
        ->assertJsonPath('profiles.0.source', 'seat')->assertJsonPath('profiles.0.hot_mass', 132_400_000);
});

it('counts each route\'s limit by itself', function () {
    Cache::flush();
    Route::middleware(['web', 'throttle:3,1'])->get('/_test/polling', fn () => 'ok');
    Route::middleware(['web', 'throttle:1,1'])->get('/_test/click', fn () => 'ok');
    actingAs(User::factory()->create());

    foreach (range(1, 3) as $time) {
        $this->get('/_test/polling')->assertOk();
    }
    $this->get('/_test/polling')->assertTooManyRequests();
    $this->get('/_test/click')->assertOk();
    $this->get('/_test/click')->assertTooManyRequests();
});
