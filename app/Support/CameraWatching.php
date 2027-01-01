<?php

declare(strict_types=1);

namespace App\Support;

use App\Events\Cameras\CameraActivityEvent;
use App\Events\Cameras\CameraControlEvent;
use App\Events\Cameras\CamerasChangedEvent;
use App\Events\MapSolarsystems\IntelChangedEvent;
use App\Models\CharacterStatus;
use App\Models\MapCamera;
use App\Models\MapCameraEvent;
use App\Models\MapConnection;
use App\Models\MapSolarsystem;
use App\Models\Signature;
use App\Support\Broadcasting\MapBroadcaster;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What a camera watches, and whether its character is still there to watch it.
 *
 * 31 Dec (Tsa: "It never turned off Luigi's watcher"): a camera watches from the system it was
 * set up in. When its character leaves that system, everything it watches is off until they're
 * back: the hole somewhere else in the same box isn't this hole, nor is that system's scanner.
 */
final class CameraWatching
{
    /** Before a camera is saved: where it watches from, and whether its character is there. */
    public static function settle(MapCamera $camera): void
    {
        if (self::movedToAnotherPlace($camera)) {
            $camera->fill(['watching_from_id' => null, 'left_at' => null]);
        }
        $here = $camera->detect && $camera->character_id !== null
            ? CharacterStatus::query()->where('character_id', $camera->character_id)->value('solarsystem_id')
            : null;
        if ($here === null) {
            return;
        }
        if ($camera->watching_from_id === null) {
            $places = self::placesOf($camera);
            if ($places === []) {
                return;
            }
            if (in_array((int) $here, $places, true)) {
                $camera->watching_from_id = (int) $here;
            }
        }
        $camera->left_at = $camera->watching_from_id === (int) $here ? null : ($camera->left_at ?? now()->toImmutable());
    }

    /** A character is in another system: its cameras there go off, or come back on. */
    public static function characterMoved(int $characterId): void
    {
        $cameras = MapCamera::query()
            ->where('character_id', $characterId)
            ->where('detect', true)
            ->whereIn('status', MapCamera::ON_STATUSES)
            ->where('last_seen_at', '>', now()->subSeconds((int) config('cameras.stale_seconds')))
            ->get();
        $changed = $cameras->filter(function (MapCamera $camera): bool {
            $was = $camera->left_at !== null;
            self::settle($camera);
            $camera->save();

            return $was !== ($camera->left_at !== null);
        });
        foreach ($changed as $camera) {
            if ($camera->left_at !== null) {
                self::unwatchHole($camera, $camera->map_connection_id, $camera->signature_id);
            } else {
                self::watchHole($camera);
            }
        }
        foreach ($changed->groupBy('map_id') as $mapId => $onMap) {
            CamerasChangedEvent::dispatch((int) $mapId);
            IntelChangedEvent::dispatch((int) $mapId);
            self::tellHoles($onMap->filter(fn (MapCamera $camera): bool => $camera->left_at !== null));
        }
        self::turnOff($changed->filter(fn (MapCamera $camera): bool => $camera->left_at !== null));
    }

    /**
     * 31 Dec (Tsa: "When you know for sure that someone stopped watching a hole (like they moved
     * systems) turn off the watching on that client"): the client's own 👁 goes off too, with its
     * cameras and the recording, as with Stop watching. Coming back doesn't turn it on again.
     *
     * @param  Collection<int, MapCamera>  $left
     */
    private static function turnOff(Collection $left): void
    {
        $clients = $left->filter(fn (MapCamera $camera): bool => $camera->user_id !== null && $camera->character_name !== null)
            ->unique(fn (MapCamera $camera): string => $camera->user_id.':'.$camera->map_id.':'.$camera->character_name);
        foreach ($clients as $camera) {
            try {
                CameraControlEvent::dispatch((int) $camera->user_id, (int) $camera->map_id, (string) $camera->character_name, false, '');
            } catch (Throwable $exception) {
                // The watch is off on the map all the same (left_at).
                Log::warning('Cameras: couldn\'t turn a client\'s watch off', ['exception' => $exception]);
            }
        }
    }

    /**
     * One notice per hole, however many boxes the character had on it.
     *
     * @param  Collection<int, MapCamera>  $left
     */
    private static function tellHoles(Collection $left): void
    {
        $onHole = $left->filter(fn (MapCamera $camera): bool => $camera->map_connection_id !== null || $camera->signature_id !== null)
            ->unique(fn (MapCamera $camera): string => $camera->map_connection_id !== null ? 'c'.$camera->map_connection_id : 's'.$camera->signature_id);
        foreach ($onHole as $camera) {
            $event = MapCameraEvent::query()->create([
                'map_camera_id' => $camera->id,
                'map_id' => $camera->map_id,
                'map_connection_id' => $camera->map_connection_id,
                'signature_id' => $camera->signature_id,
                'kind' => 'left',
                'strength' => 100,
                'while_playing' => false,
                'state' => 'confirmed',
                'happened_at' => now(),
                'expires_at' => now()->addHours((int) config('cameras.clip_hours')),
            ]);
            CameraActivityEvent::dispatch($camera->map_id, $event->id, $camera->id, $camera->name, $camera->map_connection_id, $camera->map_solarsystem_id, $camera->signature_id, 'left', $event->happened_at->toIso8601String(), 'picture');
        }
    }

    /** Put on another hole or system. A hole that got its pipe is still the same hole. */
    private static function movedToAnotherPlace(MapCamera $camera): bool
    {
        $connection = $camera->getOriginal('map_connection_id');
        $signature = $camera->getOriginal('signature_id');
        if ($connection !== null) {
            return $connection !== $camera->map_connection_id;
        }
        if ($signature !== null) {
            return $signature !== $camera->signature_id;
        }

        return $camera->isDirty(['map_connection_id', 'signature_id', 'map_solarsystem_id']);
    }

    /**
     * The systems what it's on can be watched from.
     *
     * @return list<int>
     */
    private static function placesOf(MapCamera $camera): array
    {
        $systems = match (true) {
            $camera->map_connection_id !== null => MapConnection::query()->whereKey($camera->map_connection_id)->get(['from_map_solarsystem_id', 'to_map_solarsystem_id'])
                ->flatMap(fn (MapConnection $connection): array => [$connection->from_map_solarsystem_id, $connection->to_map_solarsystem_id])->all(),
            $camera->signature_id !== null => Signature::query()->whereKey($camera->signature_id)->pluck('map_solarsystem_id')->all(),
            $camera->map_solarsystem_id !== null => [$camera->map_solarsystem_id],
            default => [],
        };

        return $systems === [] ? [] : array_values(array_map(intval(...), MapSolarsystem::query()->whereKey($systems)->pluck('solarsystem_id')->all()));
    }

    /**
     * 30 Nov: the Watching a camera started on a pipe / unjumped hole ends when the camera leaves
     * it or stops, unless another camera still watches there. Watching someone started by hand
     * (another name) is left alone.
     */
    public static function unwatchHole(MapCamera $camera, ?int $connectionId, ?int $signatureId): void
    {
        // 30 Nov: the character (the map shows "Tsa · main Tsawind · on LuigiSquirrel" from it).
        $who = $camera->character_name ?? $camera->owner_name;
        $another = fn (string $column, int $id): ?MapCamera => MapCamera::query()->whereKeyNot($camera->id)->where($column, $id)->where('detect', true)->whereNull('left_at')->whereIn('status', MapCamera::ON_STATUSES)->orderByDesc('last_seen_at')->first();
        $broadcaster = app(MapBroadcaster::class);
        if ($connectionId !== null) {
            $next = $another('map_connection_id', $connectionId);
            $connection = MapConnection::query()->find($connectionId);
            if ($connection instanceof MapConnection && $connection->mass_watched_at !== null && in_array($connection->mass_watched_by_name, [$who, $camera->owner_name], true)) {
                // 31 Dec: another camera on it: the watching goes over to that one.
                $connection->forceFill($next instanceof MapCamera ? ['mass_watched_by_name' => $next->character_name ?? $next->owner_name] : ['mass_watched_at' => null, 'mass_watched_by_name' => null])->save();
                $broadcaster->connectionsUpserted($connection->map_id, MapConnection::query()->whereKey($connection->id)->with('signatures.signatureType', 'signatures.wormhole')->withJumpSummary()->get());
            }
        }
        if ($signatureId !== null) {
            $next = $another('signature_id', $signatureId);
            $signature = Signature::query()->with('mapSolarsystem')->find($signatureId);
            if ($signature instanceof Signature && $signature->mass_watched_at !== null && in_array($signature->mass_watched_by_name, [$who, $camera->owner_name], true)) {
                $signature->forceFill($next instanceof MapCamera ? ['mass_watched_by_name' => $next->character_name ?? $next->owner_name] : ['mass_watched_at' => null, 'mass_watched_by_name' => null])->save();
                $broadcaster->signaturesChanged($signature->mapSolarsystem);
            }
        }
    }

    public static function watchHole(MapCamera $camera): void
    {
        if (! $camera->detect || $camera->left_at !== null || ! $camera->isOn()) {
            return;
        }
        $broadcaster = app(MapBroadcaster::class);
        // 30 Nov: the character (the map shows "Tsa · main Tsawind · on LuigiSquirrel" from it).
        $who = $camera->character_name ?? $camera->owner_name;
        if ($camera->map_connection_id !== null) {
            $connection = MapConnection::query()->find($camera->map_connection_id);
            if (! $connection instanceof MapConnection) {
                return;
            }
            if ($connection->mass_watched_at === null) {
                $connection->forceFill(['mass_watched_at' => now(), 'mass_watched_by_name' => $who, 'mass_watch_open' => true, 'mass_watch_touched_at' => now()])->save();
            } elseif ($connection->mass_watch_touched_at === null || $connection->mass_watch_touched_at->lt(now()->subMinutes(10))) {
                $connection->forceFill(['mass_watch_touched_at' => now()])->save();
            } else {
                return;
            }
            $broadcaster->connectionsUpserted($connection->map_id, MapConnection::query()->whereKey($connection->id)->with('signatures.signatureType', 'signatures.wormhole')->withJumpSummary()->get());

            return;
        }
        if ($camera->signature_id !== null) {
            $signature = Signature::query()->with('mapSolarsystem')->find($camera->signature_id);
            if ($signature instanceof Signature && $signature->mass_watched_at === null) {
                $signature->forceFill(['mass_watched_at' => now(), 'mass_watched_by_name' => $who])->save();
                $broadcaster->signaturesChanged($signature->mapSolarsystem);
            }
        }
    }
}
