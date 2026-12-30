<?php

declare(strict_types=1);

namespace App\Actions\MapConnections;

use App\Actions\MapRageRoll\NewStaticAction;
use App\Actions\MapRageRoll\StampChainAction;
use App\Actions\MapSolarsystem\DeleteMapSolarsystemAction;
use App\Actions\MapSolarsystem\HideMapSolarsystemsAction;
use App\Models\MapConnection;
use App\Models\MapSolarsystem;
use App\Support\Broadcasting\MapBroadcaster;
use App\Support\ChainMemory;
use Throwable;

final readonly class DeleteMapConnectionAction
{
    public function __construct(
        private DeleteMapSolarsystemAction $deleteMapSolarsystemAction,
        private MapBroadcaster $mapBroadcaster,
        private HideMapSolarsystemsAction $hideMapSolarsystemsAction,
        private StampChainAction $stampChainAction,
    ) {}

    /**
     * Patch 37: the systems this pipe links to home and nothing else does: deleting the pipe
     * (a rolled or collapsed hole) cuts them off, so they leave the map with it (hidden, chain
     * memory: a reconnect within 27 h brings them back) instead of landing in Side chains.
     * Empty when the map has no home on it, or the pipe isn't on home's chain.
     *
     * @return list<int>
     */
    public function systemsCutOffBy(MapConnection $mapConnection): array
    {
        $map = $mapConnection->map;
        $cut = $this->beyond($mapConnection);
        if ($cut === []) {
            return [];
        }

        // Only systems still on the map, never home / pinned / rally / rage ones.
        return MapSolarsystem::query()
            ->where('map_id', $map->id)
            ->whereIn('id', $cut)
            ->get()
            ->reject(fn (MapSolarsystem $system): bool => ChainMemory::isProtected($map, $system))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Everything this pipe links to home and nothing else does, kept systems included.
     *
     * @return list<int>
     */
    public function beyond(MapConnection $mapConnection): array
    {
        $map = $mapConnection->map;
        $home = $map->home_solarsystem_id === null ? null : MapSolarsystem::query()
            ->where('map_id', $map->id)
            ->where('solarsystem_id', $map->home_solarsystem_id)
            ->value('id');
        if ($home === null) {
            return [];
        }

        $edges = MapConnection::query()->where('map_id', $map->id)->get(['id', 'from_map_solarsystem_id', 'to_map_solarsystem_id']);
        $reach = function (?int $without) use ($edges, $home): array {
            $neighbours = [];
            foreach ($edges as $edge) {
                if ((int) $edge->id === $without) {
                    continue;
                }
                $neighbours[(int) $edge->from_map_solarsystem_id][] = (int) $edge->to_map_solarsystem_id;
                $neighbours[(int) $edge->to_map_solarsystem_id][] = (int) $edge->from_map_solarsystem_id;
            }
            $seen = [(int) $home => true];
            $queue = [(int) $home];
            while ($queue !== []) {
                $id = array_shift($queue);
                foreach ($neighbours[$id] ?? [] as $next) {
                    if (! isset($seen[$next])) {
                        $seen[$next] = true;
                        $queue[] = $next;
                    }
                }
            }

            return array_keys($seen);
        };

        return array_values(array_diff($reach(null), $reach((int) $mapConnection->id)));
    }

    /**
     * Patch 37: $keepChain: "Disconnect (keep as side chain)": what the pipe linked to home
     * stays on the map, in Side chains. 30 Dec: under its old names ("Alpha~1505"), so the next
     * hole can be Alpha.
     *
     * @throws Throwable
     */
    public function handle(MapConnection $mapConnection, bool $remove_map_solarsystem = false, bool $keepChain = false): void
    {
        $map = $mapConnection->map;

        $from_map_solarsystem = $mapConnection->fromMapSolarsystem;
        $to_map_solarsystem = $mapConnection->toMapSolarsystem;
        $beyond = $this->beyond($mapConnection);
        $cut_off = $keepChain ? [] : $this->systemsCutOffBy($mapConnection);

        $mapConnection->delete();

        // Patch 37: what this pipe linked to home leaves the map with it (Side chains stay for the rest).
        if ($cut_off !== []) {
            $this->hideMapSolarsystemsAction->handle($map, $cut_off);
        }
        $renamed = in_array($to_map_solarsystem->id, $beyond, true)
            ? $this->freeNames($from_map_solarsystem, $to_map_solarsystem, $beyond, $keepChain)
            : (in_array($from_map_solarsystem->id, $beyond, true) && $this->freeNames($to_map_solarsystem, $from_map_solarsystem, $beyond, $keepChain));

        $removed_system_ids = [];
        if ($remove_map_solarsystem) {
            foreach ([$from_map_solarsystem, $to_map_solarsystem] as $map_solarsystem) {
                if (in_array($map_solarsystem->id, $cut_off, true)) {
                    continue;
                }
                if ($this->checkAndRemoveMapSolarsystem($map_solarsystem)) {
                    $removed_system_ids[] = $map_solarsystem->id;
                }
            }
        }

        $this->mapBroadcaster->connectionsRemoved($map->id, [$mapConnection->id], $removed_system_ids);
        if ($renamed) {
            $this->mapBroadcaster->resync($map->id);
        }
    }

    /**
     * What stays on the map after its pipe went gives its names up, as after a rage roll. Only names
     * that came from the chain it hung on (A off home, A0 off A), not one somebody made up.
     *
     * @param  list<int>  $beyond
     */
    private function freeNames(MapSolarsystem $near, MapSolarsystem $far, array $beyond, bool $kept): bool
    {
        $base = mb_strtoupper(mb_trim((string) $far->alias));
        $nearName = mb_strtoupper(mb_trim((string) $near->alias));
        $isHome = $near->map->home_solarsystem_id === $near->solarsystem_id;
        $numbered = $isHome
            ? preg_match('/^[A-Z]$/', $base) === 1
            : $nearName !== '' && $base !== $nearName && NewStaticAction::isInChain($base, $nearName);
        // Rage lanes number on their own (1, 2, 11), per colour.
        if (! $numbered || filled($far->combat_color)) {
            return false;
        }

        return $this->stampChainAction->handle((int) $near->map_id, $base, $far->created_at->utc()->format('Hi'), (int) $near->id, $beyond, $kept) > 0;
    }

    /**
     * @throws Throwable
     */
    private function checkAndRemoveMapSolarsystem(MapSolarsystem $mapSolarsystem): bool
    {
        if (ChainMemory::isAlwaysKept($mapSolarsystem->map, $mapSolarsystem)) {
            return false;
        }

        if ($mapSolarsystem->mapConnections()->exists()) {
            return false;
        }

        // Patch 36: left with no pipe, the system is hidden (chain memory), not deleted.
        return $this->deleteMapSolarsystemAction->handle($mapSolarsystem);
    }
}
