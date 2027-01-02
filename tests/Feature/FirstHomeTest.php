<?php

declare(strict_types=1);

use App\Models\Map;
use App\Models\User;

use function Pest\Laravel\actingAs;

/**
 * 1 Jan 2027: an empty map asks which system you live in.
 */
beforeEach(function () {
    $this->map = Map::factory()->create();
    $this->user = User::factory()->ownsMap($this->map)->create();
    $this->user->update(['preferred_character_id' => $this->user->characters->first()->id]);
});

it('puts your home on an empty map', function () {
    $home = makeSolarsystem(31009201, -1.0, 'eve');

    actingAs($this->user)
        ->post(route('maps.settings.first-home', $this->map), ['solarsystem_id' => $home, 'position_x' => 200, 'position_y' => 200])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect($this->map->fresh()->home_solarsystem_id)->toBe($home)
        ->and($this->map->mapSolarsystems()->pluck('solarsystem_id')->all())->toBe([$home]);
});

it('takes only real systems and places on the map', function (array $wrong) {
    makeSolarsystem(31009202, -1.0, 'eve');

    actingAs($this->user)
        ->post(route('maps.settings.first-home', $this->map), [...['solarsystem_id' => 31009202, 'position_x' => 200, 'position_y' => 200], ...$wrong])
        ->assertSessionHasErrors(array_keys($wrong));

    expect($this->map->fresh()->home_solarsystem_id)->toBeNull();
})->with([
    'no such system' => [['solarsystem_id' => 1]],
    'off the map' => [['position_x' => 999999]],
    'no place' => [['position_y' => null]],
]);

it('is not for somebody who may not change the map', function () {
    $home = makeSolarsystem(31009203, -1.0, 'eve');

    actingAs(User::factory()->create())
        ->post(route('maps.settings.first-home', $this->map), ['solarsystem_id' => $home, 'position_x' => 200, 'position_y' => 200])
        ->assertForbidden();
});
