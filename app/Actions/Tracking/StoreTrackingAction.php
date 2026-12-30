<?php

declare(strict_types=1);

namespace App\Actions\Tracking;

use App\Actions\MapConnections\BroadcastMapConnectionAction;
use App\Actions\MapConnections\CreateMapConnectionAction;
use App\Actions\MapSolarsystem\StoreMapSolarsystemAction;
use App\Actions\MapSolarsystem\UpdateMapSolarsystemAction;
use App\Actions\Signatures\FillFarSideK162Action;
use App\Actions\Signatures\InferFarSideTypeAction;
use App\Actions\Signatures\UpdateSignatureAction;
use App\Data\SignatureData;
use App\Data\TrackingData;
use App\Enums\LifetimeStatus;
use App\Enums\MassStatus;
use App\Enums\ShipSize;
use App\Enums\SignatureCategory as SignatureCategoryEnum;
use App\Models\Map;
use App\Models\MapConnection;
use App\Models\MapSolarsystem;
use App\Models\Signature;
use App\Models\SignatureCategory;
use App\Models\Solarsystem;
use App\Traits\PositionsMapSolarsystems;
use App\Support\Broadcasting\MapBroadcaster;
use App\Support\CameraPilots;
use App\Support\ChainMemory;
use App\Support\HoleNumbers;
use App\Utilities\StargatePairDetector;
use App\Utilities\WormholeConnectionClassifier;
use Illuminate\Container\Attributes\Config;
use Illuminate\Support\Facades\DB;
use Random\RandomException;
use Throwable;

final readonly class StoreTrackingAction
{
    use PositionsMapSolarsystems;

    private const int MINIMUM_DISTANCE_Y = 40;

    private const int MINIMUM_DISTANCE_X = 120;

    private const int MAXIMUM_TRIES = 100;

    public function __construct(
        private WormholeConnectionClassifier $connectionClassifier,
        private StargatePairDetector $stargatePairDetector,
        private StoreMapSolarsystemAction $storeMapSolarsystemAction,
        private UpdateMapSolarsystemAction $updateMapSolarsystemAction,
        private CreateMapConnectionAction $storeMapConnectionRequest,
        private UpdateSignatureAction $updateSignatureAction,
        private FillFarSideK162Action $fillFarSideK162Action,
        private InferFarSideTypeAction $inferFarSideTypeAction,
        private MapBroadcaster $mapBroadcaster,
        private BroadcastMapConnectionAction $broadcastMapConnectionAction,
        #[Config('map.max_size.x')]
        private int $max_x,
        #[Config('map.max_size.y')]
        private int $max_y,
        #[Config('map.grid_size')]
        private int $grid_size,
    ) {}

    /**
     * @throws Throwable
     */
    public function handle(TrackingData $data): void
    {
        DB::transaction(function () use ($data): void {
            $origin = MapSolarsystem::query()
                ->lockForUpdate()
                ->findOrFail($data->from_map_solarsystem_id);
            $to_solarsystem = Solarsystem::query()
                ->lockForUpdate()
                ->findOrFail($data->to_solarsystem_id);

            /* If a connection between the origin and the target already
            * exists, we do not create a duplicate. We just update the
            * signature if one was provided.
            */
            if ($this->updateExistingConnection($origin, $to_solarsystem, $data)) {
                return;
            }

            if ($this->stargatePairDetector->isStargatePair($origin->solarsystem, $to_solarsystem)) {
                return;
            }

            $ship_size = $this->connectionClassifier->getSize($origin->solarsystem, $to_solarsystem);

            /* If the target system is already on the map (reached here via a
            * different connection), we link to that existing map solarsystem
            * instead of adding a duplicate. Otherwise we add it to the map.
            */
            $existing_map_solarsystem = $this->getMapSolarsystemOnMap($origin->map, $to_solarsystem);
            // Patch 36 (chain memory): a system hidden by a clear comes back as it was.
            $hidden_row = $existing_map_solarsystem instanceof MapSolarsystem ? null : MapSolarsystem::withHidden()
                ->where('map_id', $origin->map_id)
                ->isSolarsystem($to_solarsystem)
                ->whereNotNull('hidden_at')
                ->first();
            $was_hidden = $hidden_row instanceof MapSolarsystem;
            // Patch 37: a cleared system with no remembered chain beyond it is just a system again:
            // reached through a named hole it takes that hole's name, not its old one ("Alpha~1917").
            // 29 Dec: holes that must have closed by now don't count.
            $old_chain = $was_hidden && ChainMemory::openLinks($hidden_row) !== [];
            // Its holes' stamped names, noted before coming back (unhiding takes the stamps off).
            $stamped_signature_ids = $was_hidden && ! $old_chain
                ? Signature::query()->where('map_solarsystem_id', $hidden_row->id)->where('alias', 'like', '%'.ChainMemory::STAMP.'%')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all()
                : [];
            $target_map_solarsystem = $existing_map_solarsystem ?? $this->addSolarsystemToMap($origin, $to_solarsystem);
            if ($was_hidden && ! $old_chain && filled($data->alias)) {
                ChainMemory::dropOldName($target_map_solarsystem, $stamped_signature_ids);
            }
            /* Patch 39: a system already on the map (a loop) or an old chain coming back keeps its
             * name: the hole keeps its own number, which floats on the system ("also A2"), until
             * someone switches or renames it (the loop popup, the old chain's rows).
             */
            $keeps_name = ($existing_map_solarsystem instanceof MapSolarsystem || ($was_hidden && $old_chain)) && filled($target_map_solarsystem->alias);

            /* The alias goes through the update action so the broadcast payload
             * carries it — a raw update() here left other viewers (and the
             * originator's own echo) with an alias-less system.
             *
             * A system newly found from a combat chain joins that chain (its color).
             */
            $system_update = [];
            if (filled($data->alias) && ! $keeps_name) {
                $system_update['alias'] = $data->alias;
            }
            if (! $existing_map_solarsystem instanceof MapSolarsystem && filled($origin->combat_color)) {
                $system_update['combat_color'] = $origin->combat_color;
            }
            if ($system_update !== []) {
                $this->updateMapSolarsystemAction->handle($target_map_solarsystem, $system_update);
            }

            $signature = Signature::query()->find($data->signature_id);

            $mass_status = $data->mass_status ?? $this->getMassStatusForSignature($signature);
            $lifetime_status = $data->lifetime ?? $this->getLifetimeStatusForSignature($signature);

            $connection = $this->storeMapConnectionRequest->handle(
                [
                    'from_map_solarsystem_id' => $data->from_map_solarsystem_id,
                    'to_map_solarsystem_id' => $target_map_solarsystem->id,
                    'wormhole_id' => null,
                    'mass_status' => $mass_status,
                    'ship_size' => $this->getWormholeShipSize($signature) ?? $data->ship_size ?? $this->getShipSizeForSignature($signature) ?? $ship_size,
                    'lifetime' => $lifetime_status,
                ]
            );

            // Link the signature to the connection if provided
            if ($data->signature_id) {
                $signature_update = [
                    'map_connection_id' => $connection->id,
                    ...$this->getChainNumberingUpdate($signature, $data),
                    // Patch 13: jumping the hole uses up its arm (the number stays).
                    'armed_by_user_id' => null,
                    'armed_by_name' => null,
                    'armed_at' => null,
                    'armed_claimed_alias' => false,
                ];

                if ($signature instanceof Signature && $signature->signature_category_id === null) {
                    $signature_update['signature_category_id'] = $this->getWormholeCategoryId();
                }

                Signature::query()->where('id', $data->signature_id)
                    ->update($signature_update);
                // Patch 39: the number is used (numbers only count up).
                $jumped = Signature::query()->find($data->signature_id);
                if ($jumped instanceof Signature) {
                    HoleNumbers::remember($jumped);
                    CameraPilots::followHole($jumped);
                }

                $this->fillFarSideK162Action->handle($connection->id);
                // Patch 37: through a K162, the far side's type when only one fits (frigate K162 C5 → C5 = C008).
                $this->inferFarSideTypeAction->handle($connection->id);

                // The hole is jumped: everyone's map drops its placeholder (patch 12).
                $this->mapBroadcaster->signaturesChanged($origin);

                // Patch 20: the connection was sent before its hole was linked; send it again
                // with the hole (type, size, static), so others don't see a bare "≈" pipe.
                $this->broadcastMapConnectionAction->handle($connection);
            }

        }, 10);
    }

    /**
     * Lock the jumped signature's chain number to the alias chosen in the jump
     * prompt (unless it already has one), and store its Static / Wandering flags.
     *
     * @return array<string, mixed>
     */
    private function getChainNumberingUpdate(?Signature $signature, TrackingData $data): array
    {
        if (! $signature instanceof Signature) {
            return [];
        }

        $update = [];

        // A hole marked Static in the prompt moves to the static's slot even if it already had a number.
        if (filled($data->alias) && ($signature->alias === null || $data->is_static === true)) {
            $update['alias'] = $data->alias;
        }

        if ($data->is_static !== null) {
            $update['is_static'] = $data->is_static;
        }

        if ($data->is_wandering !== null) {
            $update['is_wandering'] = $data->is_wandering;
        }

        return $update;
    }

    private function getMapSolarsystemOnMap(Map $map, Solarsystem $solarsystem): ?MapSolarsystem
    {
        return $map->mapSolarsystems()
            ->isSolarsystem($solarsystem)
            ->first();
    }

    /**
     * @throws RandomException
     */
    private function addSolarsystemToMap(MapSolarsystem $origin, Solarsystem $to_solarsystem): MapSolarsystem
    {
        return $this->storeMapSolarsystemAction->handle(
            $origin->map,
            [
                'solarsystem_id' => $to_solarsystem->id,
                ...$this->guessGoodPositionForNewSolarsystem($origin),
            ]
        );
    }

    /**
     * @return array{position_x: int, position_y: int}
     *
     * @throws RandomException
     */
    private function getRandomPositionAroundSolarsystem(
        MapSolarsystem $mapSolarsystem,
    ): array {
        return $this->getRandomPositionAroundSystem(
            $mapSolarsystem,
            self::MINIMUM_DISTANCE_X,
            self::MINIMUM_DISTANCE_Y
        );
    }

    /**
     * @return array{position_x: int, position_y: int}
     *
     * @throws RandomException
     */
    private function guessGoodPositionForNewSolarsystem(
        MapSolarsystem $mapSolarsystem,
    ): array {

        // Combat chains grow downwards: the next free spot below the system jumped from.
        if (filled($mapSolarsystem->combat_color)) {
            return $this->getNextFreePosition(
                $mapSolarsystem->map,
                $mapSolarsystem,
                self::MINIMUM_DISTANCE_Y,
                self::MINIMUM_DISTANCE_X,
                self::MAXIMUM_TRIES
            );
        }

        /**
         * We want to get a good new position for the map solarsystem. Wormholes should be grouped
         */
        $latest_created_map_connection = $this->getLatestChildConnection($mapSolarsystem);

        if (! $latest_created_map_connection instanceof MapConnection) {
            return $this->getRandomPositionAroundSolarsystem($mapSolarsystem);
        }

        $latest_created_map_solarsystem = $this->getConnectionTarget($latest_created_map_connection, $mapSolarsystem);

        return $this->getNextFreePosition(
            $mapSolarsystem->map,
            $latest_created_map_solarsystem,
            self::MINIMUM_DISTANCE_Y,
            self::MINIMUM_DISTANCE_X,
            self::MAXIMUM_TRIES
        );

    }

    /**
     * Get the latest created connection that originated from this solarsystem.
     * For example if A -> B and A -> C exist, and B was created before C,
     * we want to return the connection to C.
     */
    private function getLatestChildConnection(MapSolarsystem $mapSolarsystem): ?MapConnection
    {
        return $mapSolarsystem->mapConnections->sortByDesc('created_at')
            ->filter(fn (MapConnection $mapConnection): bool => $this->excludeConnectionsToParent($mapConnection, $mapSolarsystem))
            ->first();
    }

    /**
     * We want to exclude connections that point back to the parent system.
     * For example if we have A -> B and B -> C, and we are looking for
     * connections originating from B, we want to exclude the connection
     * that points back to A (A -> B).
     */
    private function excludeConnectionsToParent(MapConnection $mapConnection, MapSolarsystem $mapSolarsystem): bool
    {
        // If the solarsystem has no alias, we can not infer
        // if the connection is relevant, so we keep it as a candidate
        if ($mapSolarsystem->alias === null) {
            return true;
        }

        $other_map_solarsystem = $this->getConnectionTarget($mapConnection, $mapSolarsystem);

        if ($other_map_solarsystem->alias === null) {
            return true;
        }

        return $other_map_solarsystem->alias > $mapSolarsystem->alias;
    }

    private function getConnectionTarget(MapConnection $mapConnection, MapSolarsystem $origin): MapSolarsystem
    {
        return $mapConnection->toMapSolarsystem->is($origin)
            ? $mapConnection->fromMapSolarsystem
            : $mapConnection->toMapSolarsystem;
    }

    /**
     * @throws Throwable
     */
    /**
     * Updates the signature of an existing connection between the origin and
     * target system. Returns true if such a connection exists (and was handled),
     * false otherwise.
     *
     * @throws Throwable
     */
    private function updateExistingConnection(
        MapSolarsystem $origin,
        Solarsystem $to_solarsystem,
        TrackingData $data,
    ): bool {

        $connections = MapConnection::query()->connectsSolarsystemsInMap($origin->map_id, $origin->solarsystem_id, $to_solarsystem->id)
            ->with('signatures:id,map_connection_id,map_solarsystem_id,signature_id')
            ->orderBy('id')
            ->get();

        if ($connections->isEmpty()) {
            return false;
        }

        $signature = Signature::query()->find($data->signature_id);

        if (! $signature instanceof Signature) {
            return true;
        }

        // The pipe this hole has already, else one whose hole on this side isn't known yet.
        $others = fn (MapConnection $connection) => $connection->signatures
            ->where('map_solarsystem_id', $origin->id)
            ->where('id', '!=', $signature->id)
            ->whereNotNull('signature_id');
        $own = $connections->firstWhere('id', $signature->map_connection_id);
        if ($own instanceof MapConnection && $others($own)->isEmpty()) {
            return true;
        }
        $connection = $connections->first(fn (MapConnection $candidate): bool => $others($candidate)->isEmpty());
        // 30 Dec: every pipe between them belongs to another hole: this is a second hole to the same
        // system (Tsa: UEF, the static, and LYT both go to B-1UJC). It gets a pipe of its own.
        if (! $connection instanceof MapConnection) {
            return false;
        }

        $update_payload = ['map_connection_id' => $connection->id];

        if ($signature->signature_category_id === null) {
            $update_payload['signature_category_id'] = $this->getWormholeCategoryId();
        }

        $this->updateSignatureAction->handle($signature, SignatureData::from($update_payload));

        return true;
    }

    private function getWormholeCategoryId(): ?int
    {
        return SignatureCategory::query()
            ->where('code', SignatureCategoryEnum::Wormhole)
            ->value('id');
    }

    private function getWormholeShipSize(?Signature $signature): ?ShipSize
    {
        // Patch 37: a "K162 - Frigate" only lets frigates through (its K162 type has no mass of its own).
        if (mb_strtolower((string) $signature?->signatureType?->extra) === 'frigate') {
            return ShipSize::Frigate;
        }

        return ShipSize::fromWormhole($signature?->wormhole);
    }

    private function getShipSizeForSignature(?Signature $signature): ?ShipSize
    {
        return $signature?->ship_size;
    }

    private function getMassStatusForSignature(?Signature $signature): MassStatus
    {
        if (! $signature instanceof Signature) {
            return MassStatus::Fresh;
        }

        return $signature->mass_status ?? MassStatus::Fresh;
    }

    private function getLifetimeStatusForSignature(?Signature $signature): LifetimeStatus
    {
        if (! $signature instanceof Signature) {
            return LifetimeStatus::Healthy;
        }

        return $signature->lifetime ?? LifetimeStatus::Healthy;
    }
}
