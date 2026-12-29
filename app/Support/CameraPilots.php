<?php

declare(strict_types=1);

namespace App\Support;

use App\Events\Cameras\CameraControlEvent;
use App\Events\Cameras\CamerasChangedEvent;
use App\Models\MapCamera;
use App\Models\MapCameraEvent;
use App\Models\MapConnection;
use App\Models\MapConnectionJump;
use App\Models\MapSolarsystem;
use App\Models\Signature;
use Illuminate\Support\Collection;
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

    /** When the jump was logged first, the camera sees it at most this much later (the app logs it at once). */
    public const int JUMP_FIRST_SECONDS = 15;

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

    /**
     * One of our tracked characters' jumps through this hole just now, for a new camera event.
     * 29 Dec: a jump explains one activation for each camera, so someone right behind us still
     * raises the alarm.
     */
    public static function recentFriendlyJump(MapCamera $camera, string $kind): ?MapConnectionJump
    {
        if ($camera->map_connection_id === null) {
            return null;
        }

        return MapConnectionJump::query()
            ->where('map_connection_id', $camera->map_connection_id)
            // One logged by hand is someone else's, or already seen.
            ->where('is_manual', false)
            ->where('created_at', '>=', now()->subSeconds(self::JUMP_FIRST_SECONDS))
            ->when($kind === 'activation', fn ($query) => $query->whereNotIn('id', self::explained($camera->id)))
            ->oldest('id')
            ->first();
    }

    /** A tracked jump was logged: camera events on that hole just before it may have been us. */
    public static function jumped(MapConnectionJump $jump): void
    {
        if ($jump->map_connection_id !== null) {
            self::settle((int) $jump->map_connection_id);
        }
    }

    /**
     * 29 Dec: puts a hole's jumps of the last minute next to what each camera saw. Only when our
     * own jumps explain every activation a camera saw are they friendly: with one too many, all of
     * them stay up. The map drops the ones that turned out to be ours.
     */
    public static function settle(int $mapConnectionId): void
    {
        try {
            $jumps = MapConnectionJump::query()
                ->where('map_connection_id', $mapConnectionId)
                ->where('is_manual', false)
                ->where('created_at', '>=', now()->subSeconds(self::SAME_JUMP_SECONDS))
                ->oldest('id')
                ->pluck('id');
            if ($jumps->isEmpty()) {
                return;
            }
            $seen = MapCameraEvent::query()
                ->where('map_connection_id', $mapConnectionId)
                ->where('happened_at', '>=', now()->subSeconds(self::SAME_JUMP_SECONDS))
                ->whereNull('map_connection_jump_id')
                ->oldest('happened_at')
                ->get();
            $changed = false;
            foreach ($seen->where('kind', 'activation')->groupBy('map_camera_id') as $cameraId => $activations) {
                $left = $jumps->diff(self::explained((int) $cameraId))->values();
                // The app already said these were ours: they take their jump first.
                [$ours, $open] = $activations->partition(fn (MapCameraEvent $event): bool => $event->side === 'friendly');
                $open = $open->where('state', 'new');
                foreach ($ours as $event) {
                    $event->update(['map_connection_jump_id' => $left->shift()]);
                }
                if ($open->isEmpty() || $left->count() < $open->count()) {
                    continue;
                }
                foreach ($open as $event) {
                    $event->update(['state' => 'confirmed', 'side' => 'friendly', 'map_connection_jump_id' => $left->shift()]);
                }
                $changed = true;
            }
            $around = $seen->where('kind', '!=', 'activation')->where('state', 'new')
                ->filter(fn (MapCameraEvent $event): bool => $event->happened_at->gte(now()->subSeconds(self::JUMP_FIRST_SECONDS)));
            foreach ($around as $event) {
                $event->update(['state' => 'confirmed', 'side' => 'friendly']);
                $changed = true;
            }
            $mapId = $changed ? MapConnection::query()->whereKey($mapConnectionId)->value('map_id') : null;
            if ($mapId !== null) {
                CamerasChangedEvent::dispatch((int) $mapId);
            }
        } catch (Throwable $exception) {
            Log::warning('Cameras: couldn\'t match jumps to what the cameras saw', ['exception' => $exception]);
        }
    }

    /**
     * 29 Dec (Tsa: "had to reclick watching Alpha"): a hole got its pipe (someone jumped it, or its
     * chain came back): what watched the hole watches the pipe. Signature's saved hook calls this;
     * whatever links holes without saving the model must call it too.
     */
    public static function followHole(Signature $signature): void
    {
        $connectionId = $signature->map_connection_id;
        if ($connectionId === null) {
            return;
        }
        // Patch 45: a hole watched before anyone jumped it: its new pipe is watched.
        if ($signature->mass_watched_at !== null) {
            MapConnection::query()->whereKey($connectionId)->whereNull('mass_watched_at')->update([
                'mass_watched_at' => $signature->mass_watched_at,
                'mass_watched_by_name' => $signature->mass_watched_by_name,
                'mass_watch_open' => true,
                'mass_watch_touched_at' => now(),
            ]);
        }
        // Patch 62b: a camera on this hole before anyone jumped it now watches the new pipe.
        $moved = MapCamera::query()->where('signature_id', $signature->id)->whereNull('map_connection_id')->update(['map_connection_id' => $connectionId]);
        MapCameraEvent::query()->where('signature_id', $signature->id)->whereNull('map_connection_id')->update(['map_connection_id' => $connectionId]);
        self::settle((int) $connectionId);
        $mapId = $moved > 0 ? MapCamera::query()->where('signature_id', $signature->id)->value('map_id') : null;
        if ($mapId !== null) {
            CamerasChangedEvent::dispatch((int) $mapId);
        }
    }

    /**
     * The jumps a camera's activations already stand for.
     *
     * @return Collection<int, int>
     */
    private static function explained(int $cameraId): Collection
    {
        return MapCameraEvent::query()
            ->where('map_camera_id', $cameraId)
            ->where('kind', 'activation')
            ->whereNotNull('map_connection_jump_id')
            ->where('happened_at', '>=', now()->subMinutes(5))
            ->pluck('map_connection_jump_id');
    }
}
