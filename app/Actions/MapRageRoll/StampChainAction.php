<?php

declare(strict_types=1);

namespace App\Actions\MapRageRoll;

use App\Models\MapSolarsystem;
use App\Models\Signature;
use App\Support\ChainMemory;

/**
 * An old chain gives its names up: every system named `base` or further down it (A, A1, A12…) and
 * the numbers locked on their signatures get the stamp ("A" → "A~1958"). Plain names that only share
 * a first letter ("Daisy") and names already stamped are left alone.
 */
final readonly class StampChainAction
{
    /**
     * @param  list<int>|null  $onlyIds  only these systems (30 Dec: the chain that was cut off)
     * @param  int|null  $exceptId  the system being rolled
     * @param  bool  $kept  30 Dec: someone kept it on the map as a side chain: it doesn't hide by itself
     */
    public function handle(int $mapId, string $base, string $stamp, ?int $exceptId = null, ?array $onlyIds = null, bool $kept = false): int
    {
        $systems = MapSolarsystem::query()
            ->where('map_id', $mapId)
            ->when($onlyIds !== null, fn ($query) => $query->whereIn('id', $onlyIds ?? []))
            ->whereNotNull('alias')
            ->get()
            ->filter(fn (MapSolarsystem $system): bool => $system->id !== $exceptId && NewStaticAction::isInChain((string) $system->alias, $base));

        foreach ($systems as $system) {
            $system->update(['alias' => NewStaticAction::stamped((string) $system->alias, $stamp), 'kept_as_side_chain' => $kept]);
        }

        Signature::query()
            ->whereIn('map_solarsystem_id', $systems->pluck('id'))
            ->whereNotNull('alias')
            ->get()
            ->filter(fn (Signature $signature): bool => ! str_contains((string) $signature->alias, ChainMemory::STAMP))
            ->each(fn (Signature $signature) => $signature->update(['alias' => NewStaticAction::stamped((string) $signature->alias, $stamp)]));

        return $systems->count();
    }
}
