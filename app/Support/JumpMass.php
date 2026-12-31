<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Character;
use App\Models\Map;
use App\Models\MapConnection;
use App\Models\MapUserSetting;
use App\Models\ShipProfile;
use App\Models\Type;
use App\Models\Wormhole;

/**
 * What a character's jump in a ship counts as on a map, and whether that ship fits the hole.
 */
final class JumpMass
{
    /**
     * Patch 34: HICs / Odysseus log as if their Zero-Point Mass Entangler were on.
     * Patch 37: a ship profile (its real fit) logs its cold or hot mass, by the pilot's JUMPING HOT switch.
     *
     * @return array{mass: int, hot: bool, thread: bool}
     */
    public static function of(Map $map, int $characterId, ?int $shipTypeId, ?int $shipItemId): array
    {
        $userId = Character::query()->whereKey($characterId)->value('user_id');
        $profile = $shipTypeId === null ? null : ShipProfile::query()->where('character_id', $characterId)->where('ship_type_id', $shipTypeId)->first();
        // Patch 53: a fit read from another ship of this type (the old one was lost): the bare hull until it's read again.
        if ($profile instanceof ShipProfile && ! $profile->fitsShip($shipItemId)) {
            $profile = null;
        }
        $setting = $userId === null ? null : MapUserSetting::query()->where('map_id', $map->id)->where('user_id', $userId)->first(['jumping_hot', 'jumping_thread', 'jumping_by_character']);
        // Patch 53: the character's pop-out switches when it has its own.
        $switches = $setting instanceof MapUserSetting ? $setting->jumpingFor($characterId) : ['hot' => false, 'thread' => false];

        return [
            'mass' => $profile instanceof ShipProfile ? $profile->jumpMass($switches['hot'], $switches['thread']) : Type::loggedJumpMass($shipTypeId),
            'hot' => $switches['hot'],
            'thread' => $switches['thread'],
        ];
    }

    /**
     * 31 Dec (three Naglfars logged through a 375M hole): whether this hull can't go through the
     * hole at all, by the hole's own type. False while the type isn't known.
     */
    public static function tooBig(?MapConnection $connection, ?int $shipTypeId): bool
    {
        $most = $connection instanceof MapConnection ? self::typeOf($connection)?->maximum_jump_mass : null;

        return $most !== null && $most > 0 && Type::loggedJumpMass($shipTypeId) > $most;
    }

    /** The hole's type, from either side (a K162 says nothing). */
    public static function typeOf(MapConnection $connection): ?Wormhole
    {
        $typed = $connection->signatures()
            ->whereNotNull('wormhole_id')
            ->with('wormhole:id,name,total_mass,maximum_jump_mass')
            ->get()
            ->map(fn ($signature): ?Wormhole => $signature->wormhole)
            ->first(fn (?Wormhole $wormhole): bool => $wormhole instanceof Wormhole && ! str_starts_with(mb_strtoupper($wormhole->name), 'K162'));

        return $typed ?? ($connection->wormhole_id !== null ? Wormhole::query()->find($connection->wormhole_id) : null);
    }
}
