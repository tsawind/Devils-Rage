<?php

declare(strict_types=1);

namespace App\Support;

use App\Events\Cameras\CameraControlEvent;
use App\Models\MapCamera;
use App\Models\MapCameraEvent;
use App\Models\MapConnectionJump;
use App\Models\MapSolarsystem;
use App\Models\Signature;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 30 Nov (Tsa): cameras follow our own pilots.
 * - A watching client whose character leaves the system stops watching there (its cameras are
 *   unpinned, so the map's Watching tab closes by itself).
 * - Our own jumps aren't hostile activations: a camera event on a hole one of our tracked
 *   characters just jumped is marked friendly (and not announced when the jump came first).
 */
final class CameraPilots
{
    /** How close a tracked jump and a camera event must be to be the same jump. */
    public const int SAME_JUMP_SECONDS = 60;

    /** A character jumped to `$toSolarsystemId`: its cameras pinned elsewhere stop watching. */
    public static function moved(int $characterId, int $toSolarsystemId): void
    {
        try {
            $cameras = MapCamera::query()
                ->where('character_id', $characterId)
                ->whereIn('status', MapCamera::ON_STATUSES)
                ->where(fn ($q) => $q->whereNotNull('map_connection_id')->orWhereNotNull('map_solarsystem_id')->orWhereNotNull('signature_id'))
                ->with(['mapConnection', 'mapSolarsystem'])
                ->get();
            $told = [];
            foreach ($cameras as $camera) {
                if (in_array($toSolarsystemId, self::systemsOf($camera), true)) {
                    continue;
                }
                $key = $camera->user_id.':'.$camera->map_id.':'.$camera->character_name;
                if ($camera->user_id === null || $camera->character_name === null || isset($told[$key])) {
                    continue;
                }
                $told[$key] = true;
                CameraControlEvent::dispatch((int) $camera->user_id, (int) $camera->map_id, (string) $camera->character_name, null, '');
            }
        } catch (Throwable $exception) {
            Log::warning('Cameras: couldn\'t follow a pilot\'s jump', ['exception' => $exception]);
        }
    }

    /**
     * The EVE solar systems a camera watches from: both ends of its pipe, its system, or the
     * system of its unjumped hole.
     *
     * @return list<int>
     */
    public static function systemsOf(MapCamera $camera): array
    {
        $mapSystems = [];
        if ($camera->mapConnection !== null) {
            $mapSystems[] = $camera->mapConnection->from_map_solarsystem_id;
            $mapSystems[] = $camera->mapConnection->to_map_solarsystem_id;
        }
        if ($camera->map_solarsystem_id !== null) {
            $mapSystems[] = $camera->map_solarsystem_id;
        }
        if ($camera->signature_id !== null) {
            $mapSystems[] = Signature::query()->whereKey($camera->signature_id)->value('map_solarsystem_id');
        }

        return MapSolarsystem::query()->whereIn('id', array_filter($mapSystems))->pluck('solarsystem_id')->map(fn ($id): int => (int) $id)->all();
    }

    /** One of our tracked characters' jumps through this hole, close to now (for a new camera event). */
    public static function recentFriendlyJump(?int $mapConnectionId): ?MapConnectionJump
    {
        if ($mapConnectionId === null) {
            return null;
        }

        return MapConnectionJump::query()
            ->where('map_connection_id', $mapConnectionId)
            ->where('created_at', '>=', now()->subSeconds(self::SAME_JUMP_SECONDS))
            ->latest('id')
            ->first();
    }

    /** A tracked jump was logged: camera events on that hole just before it were us. */
    public static function jumped(MapConnectionJump $jump): void
    {
        if ($jump->map_connection_id === null) {
            return;
        }
        try {
            MapCameraEvent::query()
                ->where('map_connection_id', $jump->map_connection_id)
                ->where('state', 'new')
                ->where('happened_at', '>=', now()->subSeconds(self::SAME_JUMP_SECONDS))
                ->update(['state' => 'confirmed', 'side' => 'friendly', 'map_connection_jump_id' => $jump->id]);
        } catch (Throwable $exception) {
            Log::warning('Cameras: couldn\'t mark a friendly jump', ['exception' => $exception]);
        }
    }
}
