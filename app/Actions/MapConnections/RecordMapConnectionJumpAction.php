<?php

declare(strict_types=1);

namespace App\Actions\MapConnections;

use App\Enums\ConnectionType;
use App\Jobs\Characters\SettleJumpShip;
use App\Models\CharacterStatus;
use App\Models\Map;
use App\Models\MapConnection;
use App\Models\MapConnectionJump;
use App\Models\MapSolarsystem;
use App\Models\Solarsystem;
use App\Support\JumpMass;
use App\Support\MassSessions;
use App\Utilities\StargatePairDetector;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Records a tracked character's jump between two solar systems against the
 * wormhole connection linking them, on every map that tracks the character.
 *
 * When the connection does not exist yet (the client creates it moments after
 * the location poll observes the jump), a pending row is stored instead and
 * claimed by ClaimPendingConnectionJumpsAction at connection creation.
 */
final readonly class RecordMapConnectionJumpAction
{
    public function __construct(
        private BroadcastMapConnectionAction $broadcastMapConnection,
        private InferMassStatusFromJumpsAction $inferMassStatus,
        private StargatePairDetector $stargatePairDetector,
    ) {}

    public function handle(
        int $character_id,
        int $from_solarsystem_id,
        int $to_solarsystem_id,
        ?int $ship_type_id,
        ?string $ship_name,
        bool $shipJustRead = false,
    ): void {
        $from_solarsystem = Solarsystem::query()->find($from_solarsystem_id);
        $to_solarsystem = Solarsystem::query()->find($to_solarsystem_id);

        if ($from_solarsystem === null || $to_solarsystem === null) {
            return;
        }

        /* A gate pair means the character travelled through a stargate, not a
         * wormhole — even a mapped wormhole connection between the same pair
         * would make the attribution ambiguous, so we record nothing.
         */
        if ($this->stargatePairDetector->isStargatePair($from_solarsystem, $to_solarsystem)) {
            return;
        }

        $maps = $this->getMapsTrackingCharacter($character_id);

        if ($maps->isEmpty()) {
            return;
        }

        $shipItemId = CharacterStatus::query()->where('character_id', $character_id)->value('ship_item_id');
        foreach ($maps as $map) {
            ['mass' => $mass, 'hot' => $hot, 'thread' => $thread] = JumpMass::of($map, $character_id, $ship_type_id, $shipItemId === null ? null : (int) $shipItemId);
            $this->recordJumpOnMap($map, $character_id, $from_solarsystem_id, $to_solarsystem_id, $ship_type_id, $ship_name, $mass, $hot, $thread, $shipJustRead);
        }
        // 30 Nov: a watching client that left its system stops watching there.
        \App\Support\CameraPilots::moved($character_id, $to_solarsystem_id);
    }

    private function recordJumpOnMap(
        Map $map,
        int $character_id,
        int $from_solarsystem_id,
        int $to_solarsystem_id,
        ?int $ship_type_id,
        ?string $ship_name,
        int $mass,
        bool $hot = false,
        bool $thread = false,
        bool $shipJustRead = false,
    ): void {
        $connection = $this->findConnection($map->id, $from_solarsystem_id, $to_solarsystem_id);

        if ($connection instanceof MapConnection && $connection->type !== ConnectionType::Wormhole) {
            return;
        }

        if (! $connection instanceof MapConnection && ! $this->originIsOnMap($map->id, $from_solarsystem_id)) {
            return;
        }

        // 31 Dec: a ship from before the jump that can't fit through this hole isn't the one that
        // jumped: not known (and no mass) until EVE has said which one it was.
        if (! $shipJustRead && JumpMass::tooBig($connection, $ship_type_id)) {
            [$ship_type_id, $ship_name, $mass] = [null, null, 0];
        }

        $planned = null;
        // Patch 37: a running mass plan: this jump logs the plan's mass for this pilot's step.
        if ($connection instanceof MapConnection) {
            $planned = MassSessions::followPlan($connection, $character_id, $from_solarsystem_id);
            if ($planned !== null && $planned > 0) {
                $mass = $planned;
            }
        }

        $jump = MapConnectionJump::query()->create([
            'map_id' => $map->id,
            'map_connection_id' => $connection?->id,
            'character_id' => $character_id,
            'from_solarsystem_id' => $from_solarsystem_id,
            'to_solarsystem_id' => $to_solarsystem_id,
            'ship_type_id' => $ship_type_id,
            'ship_name' => $ship_name,
            'mass' => $mass,
            'is_hot' => $hot,
            'is_thread' => $thread,
        ]);
        if (! $shipJustRead) {
            SettleJumpShip::dispatch($jump->id, $planned !== null && $planned > 0)->delay(now()->addSeconds(SettleJumpShip::WAIT_SECONDS));
        }
        // 30 Nov: our own jump: the hole's camera events of the last minute were us.
        \App\Support\CameraPilots::jumped($jump);

        /* Pending row: the connection may have been created between our first
         * lookup and the insert (the claim at creation time would then have
         * missed this row), so check once more and self-claim.
         */
        if (! $connection instanceof MapConnection) {
            $connection = $this->findConnection($map->id, $from_solarsystem_id, $to_solarsystem_id);

            if (! $connection instanceof MapConnection || $connection->type !== ConnectionType::Wormhole) {
                return;
            }

            $jump->update(['map_connection_id' => $connection->id]);
            \App\Support\CameraPilots::jumped($jump);
        }

        // Patch 37: a jump proves a remembered (faded) pipe is real.
        MapConnection::query()->whereKey($connection->id)->where('from_memory', true)->update(['from_memory' => false]);

        // Patch 33: the log may prove the hole reduced / critical / rolled.
        $this->inferMassStatus->handle($connection);
        $this->broadcastMapConnection->handle($connection);
    }

    /**
     * @return Collection<int, Map>
     */
    private function getMapsTrackingCharacter(int $character_id): Collection
    {
        return Map::query()
            ->whereHas('mapUserSettings', fn (Builder $query) => $query
                ->where('tracking_allowed', true)
                ->where('is_tracking', true)
                ->whereHas('user.characters', fn (Builder $query) => $query->where('id', $character_id))
            )
            ->get();
    }

    private function findConnection(int $map_id, int $from_solarsystem_id, int $to_solarsystem_id): ?MapConnection
    {
        return MapConnection::query()
            ->connectsSolarsystemsInMap($map_id, $from_solarsystem_id, $to_solarsystem_id)
            ->first();
    }

    private function originIsOnMap(int $map_id, int $solarsystem_id): bool
    {
        return MapSolarsystem::query()
            ->where('map_id', $map_id)
            ->where('solarsystem_id', $solarsystem_id)
            ->whereNotNull('position_x')
            ->exists();
    }
}
