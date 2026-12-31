<?php

declare(strict_types=1);

namespace App\Actions\MapRageRoll;

use App\Actions\MapSolarsystem\HideOldChainsAction;
use App\Models\Map;
use App\Models\MapConnection;
use App\Models\MapSolarsystem;
use App\Models\Signature;
use App\Models\WormholeStatic;
use App\Support\Broadcasting\MapBroadcaster;
use App\Support\ChainMemory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Patch 57: the static collapsed (the roll timer started): its old chain goes at once instead of
 * waiting for "New Alpha?". The chain's names get the stamp ("Alpha" → "ALPHA@1958"), the pipe
 * goes, and the chain hides unless a pilot is still in it, it's pinned or it has another way out
 * (chain memory, patch 36). 30 Dec: the static's signature goes too (Tsa: "it didn't delete the
 * static"); its name and hole type are kept on the map, so the next paste still asks "New Alpha?"
 * and the new hole takes them.
 *
 * Which pipe: the one the collapsing pilot came back through, else the rolling system's only
 * static that has a pipe. Two statics and no pilot to tell them apart: nothing is removed. A static
 * nobody jumped on the map has no pipe: just its signature goes, when it can only be that one.
 */
final readonly class CollapseStaticAction
{
    public function __construct(
        private StampChainAction $stampChainAction,
        private HideOldChainsAction $hideOldChainsAction,
        private MapBroadcaster $mapBroadcaster,
    ) {}

    /**
     * @return array{alias: string|null, hidden: int, chain: bool}|null null when no old static was found; chain: false when it was never jumped
     *
     * @throws Throwable
     */
    public function handle(Map $map, ?int $fromSolarsystemId = null): ?array
    {
        $rolling = MapSolarsystem::query()
            ->where('map_id', $map->id)
            ->where('solarsystem_id', $map->rage_roll_solarsystem_id)
            ->first();
        if ($rolling === null) {
            return null;
        }

        $connection = $this->collapsedPipe($rolling, $fromSolarsystemId);
        if ($connection === null) {
            $signature = $this->unlinkedStatic($rolling, $fromSolarsystemId);
            if ($signature === null) {
                return null;
            }
            $this->remove($map, $signature);
            $this->tellEveryone($map, $rolling);

            return ['alias' => $signature->alias, 'hidden' => 0, 'chain' => false];
        }
        $farId = $connection->from_map_solarsystem_id === $rolling->id ? $connection->to_map_solarsystem_id : $connection->from_map_solarsystem_id;
        $far = MapSolarsystem::query()->find($farId);
        if ($far === null) {
            return null;
        }

        $alias = DB::transaction(function () use ($map, $rolling, $connection, $far): ?string {
            $signature = Signature::query()
                ->where('map_solarsystem_id', $rolling->id)
                ->where('map_connection_id', $connection->id)
                ->first() ?? $this->untiedStatic($rolling, $far);
            $base = mb_strtoupper(mb_trim((string) ($signature->alias ?? $far->alias ?? '')));

            if ($base !== '' && ! str_contains($base, ChainMemory::STAMP)) {
                $this->stampChainAction->handle((int) $rolling->map_id, $base, $far->created_at->utc()->format('Hi'), (int) $rolling->id);
            }
            $connection->delete();
            if ($signature instanceof Signature) {
                $this->remove($map, $signature);
            }

            return $base !== '' ? $base : null;
        });

        $hidden = $this->hideOldChainsAction->handle($map, [$far->id]);
        $this->tellEveryone($map, $rolling);

        return ['alias' => $alias, 'hidden' => count($hidden), 'chain' => true];
    }

    /** The signature goes; the new static gets its name and, when nobody typed it, its hole type. */
    private function remove(Map $map, Signature $signature): void
    {
        $map->update(['rage_roll_old_static' => [
            'alias' => $signature->alias,
            'signature_id' => $signature->signature_id,
            'wormhole_id' => $signature->wormhole_id,
            'signature_type_id' => $signature->signature_type_id,
        ]]);
        Signature::query()->whereKey($signature->id)->delete();
    }

    private function tellEveryone(Map $map, MapSolarsystem $rolling): void
    {
        $this->mapBroadcaster->metadataUpdated($map);
        $this->mapBroadcaster->signaturesChanged($rolling);
        $this->mapBroadcaster->resync($map->id);
    }

    /** The static whose pipe was never tied to its signature (jumped as "Unknown"): same name as the far side. */
    private function untiedStatic(MapSolarsystem $rolling, MapSolarsystem $far): ?Signature
    {
        $static = $this->loneStatic($rolling);

        return $static !== null && ($static->alias === null || mb_strtoupper(mb_trim((string) $static->alias)) === mb_strtoupper(mb_trim((string) $far->alias))) ? $static : null;
    }

    /** The static nobody jumped on the map, unless the pilot came back through another of its pipes. */
    private function unlinkedStatic(MapSolarsystem $rolling, ?int $fromSolarsystemId): ?Signature
    {
        if ($fromSolarsystemId !== null) {
            $from = MapSolarsystem::query()->where('map_id', $rolling->map_id)->where('solarsystem_id', $fromSolarsystemId)->value('id');
            $cameByPipe = $from !== null && MapConnection::query()
                ->where('map_id', $rolling->map_id)
                ->where(fn (Builder $query): Builder => $query
                    ->where(fn (Builder $pair): Builder => $pair->where('from_map_solarsystem_id', $rolling->id)->where('to_map_solarsystem_id', $from))
                    ->orWhere(fn (Builder $pair): Builder => $pair->where('from_map_solarsystem_id', $from)->where('to_map_solarsystem_id', $rolling->id)))
                ->exists();
            if ($cameByPipe) {
                return null;
            }
        }

        return $this->loneStatic($rolling);
    }

    /** The rolling system's only marked static, without a pipe, in a system with one static. */
    private function loneStatic(MapSolarsystem $rolling): ?Signature
    {
        $statics = Signature::query()->where('map_solarsystem_id', $rolling->id)->where('is_static', true)->get();
        if ($statics->count() !== 1 || $statics->first()?->map_connection_id !== null) {
            return null;
        }

        return WormholeStatic::query()->where('wormhole_system_id', $rolling->solarsystem_id)->count() > 1 ? null : $statics->first();
    }

    private function collapsedPipe(MapSolarsystem $rolling, ?int $fromSolarsystemId): ?MapConnection
    {
        $touching = fn (Builder $query): Builder => $query
            ->where('from_map_solarsystem_id', $rolling->id)
            ->orWhere('to_map_solarsystem_id', $rolling->id);

        if ($fromSolarsystemId !== null) {
            $from = MapSolarsystem::query()->where('map_id', $rolling->map_id)->where('solarsystem_id', $fromSolarsystemId)->first();
            if ($from === null || $from->id === $rolling->id) {
                return null;
            }

            $connection = MapConnection::query()
                ->where('map_id', $rolling->map_id)
                ->where(fn (Builder $query): Builder => $query
                    ->where(fn (Builder $pair): Builder => $pair->where('from_map_solarsystem_id', $rolling->id)->where('to_map_solarsystem_id', $from->id))
                    ->orWhere(fn (Builder $pair): Builder => $pair->where('from_map_solarsystem_id', $from->id)->where('to_map_solarsystem_id', $rolling->id)))
                ->first();
            // Only a static's pipe: coming back through a wandering hole removes nothing.
            $ours = $connection === null ? null : Signature::query()->where('map_solarsystem_id', $rolling->id)->where('map_connection_id', $connection->id)->first();

            return $ours !== null && ! $ours->is_static ? null : $connection;
        }

        $statics = Signature::query()
            ->where('map_solarsystem_id', $rolling->id)
            ->where('is_static', true)
            ->whereNotNull('map_connection_id')
            ->pluck('map_connection_id');
        if ($statics->count() !== 1) {
            return null;
        }

        return MapConnection::query()->where('map_id', $rolling->map_id)->where($touching)->find($statics->first());
    }
}
