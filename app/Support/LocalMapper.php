<?php

declare(strict_types=1);

namespace App\Support;

use App\Actions\Map\CreateMapAction;
use App\Enums\MapLayout;
use App\Models\Character;
use App\Models\Map;
use App\Models\User;
use Throwable;

/**
 * 1 Jan 2027 (Tsa: "I want this whole setup to work standalone without relying on our server"):
 * the mapper on a pilot's own PC. Everybody on the PC is one account; who they are comes from the
 * desktop app, which also says who is logged in to EVE and where (EVE's own chat logs).
 */
final class LocalMapper
{
    public const string MAP_NAME = 'My map';

    public static function on(): bool
    {
        return (bool) config('local.enabled') && mb_strlen((string) config('local.key')) >= 32;
    }

    public static function opens(string $key): bool
    {
        return self::on() && hash_equals((string) config('local.key'), $key);
    }

    /** The PC's one account. */
    public static function user(): ?User
    {
        return User::query()->oldest('id')->first();
    }

    /**
     * The pilots on this PC. Ones it doesn't name any more stay (their jumps are in the log).
     *
     * @param  list<array{id: int, name: string}>  $pilots
     *
     * @throws Throwable
     */
    public static function pilots(array $pilots, ?int $main): User
    {
        $user = self::user() ?? User::query()->create(['name' => $pilots[0]['name'] ?? 'Pilot']);
        foreach ($pilots as $pilot) {
            $character = Character::query()->updateOrCreate(['id' => $pilot['id']], ['name' => $pilot['name'], 'user_id' => $user->id]);
            $character->characterStatus()->firstOrCreate();
        }
        if ($main !== null && $user->characters()->whereKey($main)->exists()) {
            $user->update(['preferred_character_id' => $main]);
        }

        return $user->refresh();
    }

    /** First time on a map here: it's their own PC, so their pilots are on it and nothing is asked. */
    public static function settle(User $user, Map $map): void
    {
        $settings = $user->mapUserSettings()->firstOrCreate(['map_id' => $map->id]);
        if ($settings->wasRecentlyCreated) {
            $settings->update(['tracking_allowed' => true, 'is_tracking' => true, 'introduction_confirmed_at' => now()]);
        }
    }

    /**
     * The map it opens on: the one opened last time, else the first, else a new one.
     *
     * @throws Throwable
     */
    public static function map(User $user): ?Map
    {
        $map = Map::query()->oldest('id')->first();
        $character = $user->active_character;
        if (! $map instanceof Map && $character instanceof Character) {
            $map = app(CreateMapAction::class)->handle($character, ['name' => self::MAP_NAME]);
            // Systems find their own place, as on the corp's map.
            $map->update(['layout' => MapLayout::Tree]);
        }
        if ($map instanceof Map) {
            self::settle($user, $map);
        }

        return $map;
    }
}
