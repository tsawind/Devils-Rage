<?php

declare(strict_types=1);

namespace App\Actions\MapConnections;

use App\Models\MapConnectionJump;
use App\Models\Type;
use App\Support\Actor;

/**
 * Applies a manual correction to a logged jump (tracked or manual) and pushes
 * the refreshed mass summary to the map.
 *
 * @phpstan-type JumpCorrectionData array{direction?: string, ship_type_id?: int|null, mass?: int, kind?: string, side?: string|null, fit?: array<string, bool>|null}
 */
final readonly class UpdateMapConnectionJumpAction
{
    public function __construct(private BroadcastMapConnectionAction $broadcastMapConnection, private InferMassStatusFromJumpsAction $inferMassStatus) {}

    /**
     * @param  JumpCorrectionData  $data
     */
    public function handle(MapConnectionJump $jump, array $data): MapConnectionJump
    {
        $connection = $jump->mapConnection()->with('fromMapSolarsystem', 'toMapSolarsystem')->firstOrFail();

        $attributes = [];

        if (array_key_exists('direction', $data)) {
            $attributes['direction_known'] = $data['direction'] !== 'unknown';
            $outbound = $data['direction'] !== 'inbound';
            $attributes['from_solarsystem_id'] = $outbound
                ? $connection->fromMapSolarsystem->solarsystem_id
                : $connection->toMapSolarsystem->solarsystem_id;
            $attributes['to_solarsystem_id'] = $outbound
                ? $connection->toMapSolarsystem->solarsystem_id
                : $connection->fromMapSolarsystem->solarsystem_id;
        }

        if (array_key_exists('ship_type_id', $data)) {
            $attributes['ship_type_id'] = $data['ship_type_id'];
        }

        if (array_key_exists('mass', $data)) {
            $attributes['mass'] = $data['mass'];
        } elseif (isset($data['ship_type_id'])) {
            // Patch 34: HICs / Odysseus log as if their Zero-Point Mass Entangler were on.
            $attributes['mass'] = Type::loggedJumpMass($data['ship_type_id']);
        }

        // Patch 37: a HOT / SEMI / COLD / 🧵 button says how it went through; who changed it shows as ✎.
        if (array_key_exists('kind', $data)) {
            $attributes['is_hot'] = in_array($data['kind'], ['hot', 'semi'], true);
            $attributes['is_thread'] = $data['kind'] === 'thread';
        }
        // Patch 39: hand-added rows say who went through and how they were fitted.
        if (array_key_exists('side', $data)) {
            $attributes['side'] = $data['side'];
        }
        if (array_key_exists('fit', $data)) {
            $attributes['fit'] = $data['fit'];
        }
        $attributes['edited_by_name'] = Actor::name();

        $jump->update($attributes);
        $this->inferMassStatus->afterCorrection($connection);

        $this->broadcastMapConnection->handle($connection);

        return $jump;
    }
}
