<?php

declare(strict_types=1);

namespace App\Actions\MapConnections;

use App\Enums\MassStatus;
use App\Models\MapConnection;
use App\Support\JumpMass;

/**
 * Patch 33: logged jumps can prove a hole's status. A hole spawns with its type's mass
 * ±10%, so once the logged mass passes half of the biggest it can be it IS reduced, past
 * 90% of it it IS critical, and past all of it it must have rolled (V753, 3.3 B: 1,815 M,
 * 3,267 M, 3,630 M). Logged mass is base ship mass, so the real hole is at least that far
 * gone. Only ever makes the status worse; a hand-set status is never improved.
 */
final readonly class InferMassStatusFromJumpsAction
{
    public const float REDUCED_SHARE = 0.55;

    public const float CRITICAL_SHARE = 0.99;

    public const float ROLLED_SHARE = 1.1;

    /** Returns true when it changed the connection. */
    public function handle(MapConnection $connection): bool
    {
        $total = $this->totalMass($connection);
        if ($total === null) {
            return false;
        }

        $logged = (int) $connection->jumps()->sum('mass');
        $changes = [];

        $proven = match (true) {
            $logged >= $total * self::CRITICAL_SHARE => MassStatus::Critical,
            $logged >= $total * self::REDUCED_SHARE => MassStatus::Reduced,
            default => null,
        };
        $current = $connection->mass_status instanceof MassStatus ? $connection->mass_status : MassStatus::tryFrom((string) $connection->mass_status);
        if ($proven instanceof MassStatus && $this->severity($proven) > $this->severity($current)) {
            $changes['mass_status'] = $proven;
            $changes['mass_status_from_log'] = true;
        }

        $rolled = $logged >= $total * self::ROLLED_SHARE;
        if ($rolled !== (bool) $connection->should_have_rolled) {
            $changes['should_have_rolled'] = $rolled;
        }

        if ($changes === []) {
            return false;
        }

        $connection->statusFromLog = isset($changes['mass_status']);
        $connection->update($changes);
        $connection->statusFromLog = false;
        if (isset($changes['mass_status'])) {
            $connection->signatures()->update(['mass_status' => $changes['mass_status']]);
        }

        return true;
    }

    /**
     * 31 Dec: a jump was corrected or taken off. What the log said then can be too much now: a
     * status only the log set goes back to what's left of the proof, and "should have rolled" goes.
     * A status someone set by hand stays.
     */
    public function afterCorrection(MapConnection $connection): bool
    {
        $connection->refresh();
        $current = $connection->mass_status instanceof MassStatus ? $connection->mass_status : MassStatus::tryFrom((string) $connection->mass_status);
        if ($connection->mass_status_from_log && $this->severity($current) > 1) {
            $total = $this->totalMass($connection);
            $logged = (int) $connection->jumps()->sum('mass');
            $proven = match (true) {
                $total === null => $current,
                $logged >= $total * self::CRITICAL_SHARE => MassStatus::Critical,
                $logged >= $total * self::REDUCED_SHARE => MassStatus::Reduced,
                default => MassStatus::Fresh,
            };
            if ($this->severity($proven) < $this->severity($current)) {
                $connection->statusFromLog = true;
                $connection->update(['mass_status' => $proven, 'mass_status_from_log' => true]);
                $connection->statusFromLog = false;
                $connection->signatures()->update(['mass_status' => $proven]);
                $this->handle($connection);

                return true;
            }
        }

        return $this->handle($connection);
    }

    private function totalMass(MapConnection $connection): ?float
    {
        $wormhole = JumpMass::typeOf($connection);
        $total = $wormhole?->total_mass;

        return $total !== null && $total > 0 ? (float) $total : null;
    }

    private function severity(?MassStatus $status): int
    {
        return match ($status) {
            MassStatus::Critical => 3,
            MassStatus::Reduced => 2,
            default => 1,
        };
    }
}
