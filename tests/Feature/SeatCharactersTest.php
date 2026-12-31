<?php

declare(strict_types=1);

use App\Models\Character;
use App\Models\EsiToken;
use App\Models\User;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;

/**
 * Patch 49: SeAT's My accounts asks which characters are logged in to the mapper, and its
 * "add to the mapper" button returns to SeAT afterwards.
 */
const SEAT_TEST_KEY = 'a-very-long-shared-key-for-the-seat-bot-1234567890';

beforeEach(function (): void {
    config(['services.seat_bot.key' => SEAT_TEST_KEY, 'services.seat_bot.url' => 'https://seat.example.test']);
});

function mapperToken(Character $character, ?string $refresh = 'refresh', bool $allScopes = true): void
{
    EsiToken::query()->insert([
        'character_id' => $character->id,
        'character_owner_hash' => 'hash',
        'access_token' => 'access',
        'refresh_token' => $refresh,
        'expires_at' => now()->addMinutes(20),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    // 30 Nov: a working login has every permission the mapper asks for now.
    if ($allScopes) {
        EsiToken::query()->where('character_id', $character->id)->sole()->esiScopes()->sync(App\Models\EsiScope::query()->where('is_default', true)->pluck('id'));
    }
}

it('tells SeAT which characters have a working mapper login', function () {
    $in = Character::factory()->create();
    $lost = Character::factory()->create();
    mapperToken($in);
    mapperToken($lost, null);

    getJson(route('seat-api.characters', ['ids' => "{$in->id},{$lost->id},999,abc"]), ['X-DR-Key' => SEAT_TEST_KEY])
        ->assertSuccessful()
        ->assertExactJson([
            'characters' => [(string) $in->id => true, (string) $lost->id => false, '999' => false],
            'known' => [(string) $in->id => true, (string) $lost->id => true, '999' => false],
            'missing' => [(string) $in->id => []],
            'chat_log_off' => [],
        ]);
});

it('asks for a new mapper login when it lacks a permission the mapper asks for now', function () {
    $old = Character::factory()->create();
    mapperToken($old, 'refresh', false);
    App\Models\EsiScope::query()->updateOrCreate(['name' => 'esi-universe.read_structures.v1'], ['is_default' => true]);

    getJson(route('seat-api.characters', ['ids' => (string) $old->id]), ['X-DR-Key' => SEAT_TEST_KEY])
        ->assertSuccessful()
        ->assertJsonPath('characters.'.$old->id, false)
        ->assertJsonPath('known.'.$old->id, true);
});

it('tells SeAT which characters have EVE\'s Log Chat to File off (Patch 54)', function () {
    $off = Character::factory()->create(['chat_log_to_file' => false]);
    $on = Character::factory()->create(['chat_log_to_file' => true]);
    $unknown = Character::factory()->create();

    getJson(route('seat-api.characters', ['ids' => "{$off->id},{$on->id},{$unknown->id}"]), ['X-DR-Key' => SEAT_TEST_KEY])
        ->assertSuccessful()
        ->assertJsonPath('chat_log_off', [(int) $off->id]);
});

it('tells SeAT what a login lacks, for an ally that shares less', function () {
    $ally = Character::factory()->create();
    App\Models\EsiScope::query()->updateOrCreate(['name' => 'esi-mail.send_mail.v1'], ['is_default' => true]);
    mapperToken($ally);
    EsiToken::query()->where('character_id', $ally->id)->sole()->esiScopes()->detach(App\Models\EsiScope::query()->where('name', 'esi-mail.send_mail.v1')->pluck('id'));

    getJson(route('seat-api.characters', ['ids' => (string) $ally->id]), ['X-DR-Key' => SEAT_TEST_KEY])
        ->assertJsonPath('characters.'.$ally->id, false)
        ->assertJsonPath('missing.'.$ally->id, ['esi-mail.send_mail.v1']);
});

it('drops a character\'s logins when it is set to Public on SeAT', function () {
    $public = Character::factory()->create();
    $other = Character::factory()->create();
    mapperToken($public);
    mapperToken($other);

    $this->postJson(route('seat-api.forget-character'), ['character' => $public->id])->assertUnauthorized();
    $this->postJson(route('seat-api.forget-character'), ['character' => $public->id], ['X-DR-Key' => SEAT_TEST_KEY])->assertExactJson(['forgotten' => 1]);

    expect(EsiToken::query()->pluck('character_id')->map(fn ($id): int => (int) $id)->all())->toBe([(int) $other->id])
        ->and(Character::query()->find($public->id))->not->toBeNull();
});

it('asks EVE for no more than an ally shares', function () {
    foreach (['esi-location.read_location.v1', 'esi-ui.write_waypoint.v1', 'esi-skills.read_skills.v1', 'esi-fleets.read_fleet.v1', 'esi-mail.send_mail.v1', 'esi-characters.read_standings.v1'] as $name) {
        App\Models\EsiScope::query()->updateOrCreate(['name' => $name], ['is_default' => true]);
    }
    actingAs(User::factory()->create());

    $response = get(route('characters.add-from-seat', ['return' => 'https://seat.example.test/devilsrage/your-accounts?done=1', 'share' => 'location,skills', 'character' => 77]));
    $response->assertRedirect(route('eve.show', ['add_to_account' => 1]));
    parse_str((string) parse_url((string) get(route('eve.show', ['add_to_account' => 1]))->headers->get('Location'), PHP_URL_QUERY), $asked);
    $scopes = explode(' ', (string) $asked['scope']);

    expect($scopes)->toContain('esi-location.read_location.v1', 'esi-ui.write_waypoint.v1', 'esi-skills.read_skills.v1')
        ->not->toContain('esi-mail.send_mail.v1')
        ->not->toContain('esi-fleets.read_fleet.v1')
        ->not->toContain('esi-characters.read_standings.v1');

    // A login started later on its own asks for everything again.
    parse_str((string) parse_url((string) get(route('eve.show', ['add_to_account' => 1]))->headers->get('Location'), PHP_URL_QUERY), $later);
    expect(explode(' ', (string) $later['scope']))->toContain('esi-mail.send_mail.v1');
});

it('sends a pilot the mapper knows back to SeAT when signed out here, and lets a new one in', function () {
    $return = 'https://seat.example.test/devilsrage/your-accounts?done=1';

    get(route('characters.add-from-seat', ['return' => $return, 'known' => 1]))->assertRedirect($return.'&mapper=signed-out')->assertSessionMissing('redirect_to');
    get(route('characters.add-from-seat', ['return' => $return]))->assertRedirect(route('eve.show'))->assertSessionHas('redirect_to', $return);
});

it('answers SeAT only with the shared key', function () {
    getJson(route('seat-api.characters', ['ids' => '1']))->assertUnauthorized();
    getJson(route('seat-api.characters', ['ids' => '1']), ['X-DR-Key' => 'wrong'])->assertUnauthorized();

    config(['services.seat_bot.key' => '']);
    getJson(route('seat-api.characters', ['ids' => '1']), ['X-DR-Key' => ''])->assertNotFound();
});

it('adds a character and goes back to the SeAT page it came from', function () {
    actingAs(User::factory()->create());

    get(route('characters.add-from-seat', ['return' => 'https://seat.example.test/devilsrage/accounts#acct-3']))
        ->assertRedirect(route('eve.show', ['add_to_account' => 1]))
        ->assertSessionHas('redirect_to', 'https://seat.example.test/devilsrage/accounts#acct-3');
});

it('adds a public-only character without asking EVE for permissions', function () {
    actingAs(User::factory()->create());

    get(route('characters.add-from-seat', ['public' => 1]))
        ->assertRedirect(route('eve.show', ['add_to_account' => 1, 'without_scopes' => 1]));
});

it('never sends you back anywhere but our SeAT', function (string $return) {
    actingAs(User::factory()->create());

    get(route('characters.add-from-seat', ['return' => $return]))
        ->assertRedirect(route('eve.show', ['add_to_account' => 1]))
        ->assertSessionMissing('redirect_to');
})->with([
    'another site' => 'https://evil.example.test/devilsrage/accounts',
    'plain http' => 'http://seat.example.test/devilsrage/accounts',
    'look-alike host' => 'https://seat.example.test.evil.test/',
    'not an address' => 'javascript:alert(1)',
]);

it('asks you to log in to the mapper first', function () {
    get(route('characters.add-from-seat'))->assertRedirect(route('login'));
});
