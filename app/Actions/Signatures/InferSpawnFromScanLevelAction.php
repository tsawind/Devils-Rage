<?php

declare(strict_types=1);

namespace App\Actions\Signatures;

use App\Models\Signature;
use App\Models\WormholeStatic;

/**
 * 7 Dec (Tsa: "We know DTG is not the static because it is a level 2 wormhole, Daisy's static
 * is always a level 1 wormhole"): a hole of the static's type whose scanning difficulty level
 * differs from the static's is a wandering hole. The static's level comes from the same type
 * marked static in this system, else from that type marked static anywhere (the level seen most).
 * Holes already marked static or wandering by hand are left as they are.
 */
final readonly class InferSpawnFromScanLevelAction
{
    /**
     * Check every hole of this one's type in its system (a new level on one can settle another).
     *
     * @return list<int> the signatures marked wandering
     */
    public function handle(Signature $signature): array
    {
        if ($signature->wormhole_id === null) {
            return [];
        }

        $holes = Signature::query()
            ->where('map_solarsystem_id', $signature->map_solarsystem_id)
            ->where('wormhole_id', $signature->wormhole_id)
            ->get();

        $marked = [];
        foreach ($holes as $hole) {
            if ($this->isWandering($hole, $holes->all())) {
                $hole->update(['is_wandering' => true]);
                $marked[] = $hole->id;
            }
        }

        return $marked;
    }

    /**
     * @param  array<int, Signature>  $sameType
     */
    private function isWandering(Signature $hole, array $sameType): bool
    {
        if ($hole->scan_level === null || $hole->is_static || $hole->is_wandering) {
            return false;
        }
        if (str_starts_with(mb_strtoupper((string) $hole->wormhole?->name), 'K162')) {
            return false;
        }

        $solarsystemId = $hole->mapSolarsystem()->value('solarsystem_id');
        $isStaticType = WormholeStatic::query()
            ->where('wormhole_system_id', $solarsystemId)
            ->where('wormhole_id', $hole->wormhole_id)
            ->exists();
        if (! $isStaticType) {
            return false;
        }

        $staticLevel = $this->staticLevel($hole, $sameType);

        return $staticLevel !== null && $staticLevel !== $hole->scan_level;
    }

    /**
     * @param  array<int, Signature>  $sameType
     */
    private function staticLevel(Signature $hole, array $sameType): ?int
    {
        foreach ($sameType as $other) {
            if ($other->id !== $hole->id && $other->is_static && $other->scan_level !== null) {
                return $other->scan_level;
            }
        }

        $seen = Signature::query()
            ->where('wormhole_id', $hole->wormhole_id)
            ->where('is_static', true)
            ->whereNotNull('scan_level')
            ->selectRaw('scan_level, count(*) as seen')
            ->groupBy('scan_level')
            ->orderByDesc('seen')
            ->first();

        return $seen?->scan_level === null ? null : (int) $seen->scan_level;
    }
}
