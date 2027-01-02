<?php

declare(strict_types=1);

namespace App\Support;

use App\Jobs\Characters\DispatchCharacterStatusEvents;
use App\Models\Character;
use App\Models\CharacterStatus;
use App\Models\User;

/**
 * 1 Jan 2027 (Tsa: "I don't see his characters on the mapper at all"): a pilot whose EVE client the
 * app sees open is on the map without an EVE login too: where he is comes from EVE's chat logs.
 * Only what EVE itself would say (the ship, docked or not) stays unknown.
 */
final class AppPresence
{
    /** The app says it again every two minutes. */
    public const int MINUTES = 5;

    /**
     * @param  list<string>  $names  the pilots whose clients are open on this person's PC
     * @param  list<string>|null  $closed  the ones that were and aren't any more (null: everyone else, when this is the only PC)
     */
    public static function open(User $user, array $names, ?array $closed = []): void
    {
        $names = array_map(mb_strtolower(...), $names);
        $closed = $closed === null ? null : array_map(mb_strtolower(...), $closed);
        $changed = [];
        $withLogin = $user->characters()->hasTokenWithTrackingScopes()->pluck('id')->flip();
        $statuses = CharacterStatus::query()->whereIn('character_id', $user->characters()->select('id'))->with('character:id,name')->get();
        foreach ($statuses as $status) {
            $name = mb_strtolower($status->character->name);
            $here = in_array($name, $names, true);
            $was = self::seen($status);
            // Somebody with two PCs: the other one's clients are still open.
            if (! $here && $closed !== null && ! in_array($name, $closed, true)) {
                continue;
            }
            if ($here) {
                // With a login EVE itself says who's online.
                $status->update(['app_seen_at' => now()] + ($withLogin->has($status->character_id) ? [] : ['is_online' => true, 'last_online_at' => now()]));
            } elseif ($was) {
                $status->update(['app_seen_at' => null] + ($withLogin->has($status->character_id) ? [] : ['is_online' => false]));
            }
            if ($here !== $was) {
                $changed[] = $status->character_id;
            }
        }
        if ($changed !== []) {
            DispatchCharacterStatusEvents::broadcastFor($changed);
        }
    }

    /** Clients the app has stopped talking about (closed app, PC off): off the map. */
    public static function expire(): void
    {
        $old = CharacterStatus::query()->where('app_seen_at', '<', now()->subMinutes(self::MINUTES))->pluck('character_id')->all();
        if ($old === []) {
            return;
        }
        $withLogin = Character::query()->whereIn('id', $old)->hasTokenWithTrackingScopes()->pluck('id')->all();
        CharacterStatus::query()->whereIn('character_id', array_values(array_diff($old, $withLogin)))->update(['is_online' => false]);
        CharacterStatus::query()->whereIn('character_id', $old)->update(['app_seen_at' => null]);
        DispatchCharacterStatusEvents::broadcastFor(array_values($old));
    }

    public static function seen(CharacterStatus $status): bool
    {
        return $status->app_seen_at !== null && $status->app_seen_at->isAfter(now()->subMinutes(self::MINUTES));
    }
}
