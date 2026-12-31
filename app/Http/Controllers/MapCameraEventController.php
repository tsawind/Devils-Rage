<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Events\Cameras\CameraActivityEvent;
use App\Events\Cameras\CamerasChangedEvent;
use App\Events\MapSolarsystems\IntelChangedEvent;
use App\Models\Map;
use App\Models\MapCamera;
use App\Models\MapCameraEvent;
use App\Models\MapConnectionJump;
use App\Models\MapShareLink;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Patch 62: what a hole camera saw. The camera's page sends a possible jump (activation, a
 * ship appearing / vanishing at the hole) with a ~10 s clip and a still; members confirm it
 * (after logging the jump the usual way, which links it here) or dismiss it. Files are
 * private (local disk) and deleted when the event expires.
 */
final class MapCameraEventController extends Controller
{
    private const string DISK = 'local';

    public function store(Request $request, MapCamera $mapCamera): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($mapCamera->user_id === $user->id && $mapCamera->status !== 'ended', 403);
        $maxKb = (int) config('cameras.max_clip_kb');
        $data = $request->validate([
            'kind' => ['required', Rule::in(MapCameraEvent::KINDS)],
            'strength' => ['sometimes', 'integer', 'between:0,100'],
            'happened_at' => ['sometimes', 'date'],
            'heard_by' => ['sometimes', Rule::in(['picture', 'sound', 'both'])],
            'while_playing' => ['sometimes', 'boolean'],
            'clip' => ['sometimes', 'file', 'max:'.$maxKb, 'mimetypes:video/webm,video/mp4,video/x-matroska,application/octet-stream'],
            'still' => ['sometimes', 'file', 'max:'.$maxKb, 'mimes:jpg,jpeg,png,webp'],
            'incident_id' => ['sometimes', 'nullable', 'integer'],
            // 29 Dec: one of the sender's own characters on that PC changed system right before it.
            'ours' => ['sometimes', 'boolean'],
        ]);
        // 31 Dec: its character is in another system: this isn't what it was put on.
        if ($mapCamera->left_at !== null) {
            return response()->json(['ignored' => true]);
        }
        // Patch 62p: part of an incident this pilot's cameras already reported (same map, the
        // last few minutes); anything else starts its own.
        $incident = isset($data['incident_id']) ? MapCameraEvent::query()
            ->where('map_id', $mapCamera->map_id)
            ->whereNull('incident_id')
            ->where('happened_at', '>', now()->subMinutes(5))
            ->whereHas('camera', fn ($query) => $query->where('user_id', $user->id))
            ->find($data['incident_id']) : null;
        $folder = 'camera-events/'.$mapCamera->map_id;
        $clip = $request->file('clip');
        $still = $request->file('still');
        $happened = isset($data['happened_at']) ? now()->parse((string) $data['happened_at']) : now();
        if ($happened->gt(now()) || $happened->lt(now()->subMinutes(10))) {
            $happened = now();
        }

        // 30 Nov: one of our tracked pilots just jumped this hole: it's us, not an activation to announce.
        $jump = in_array($data['kind'], MapCameraEvent::NOT_A_JUMP, true) ? null : \App\Support\CameraPilots::recentFriendlyJump($mapCamera, $data['kind']);
        $friendly = $jump instanceof MapConnectionJump || ($data['ours'] ?? false);
        $sight = in_array($data['kind'], ['blind', 'sighted'], true);
        $event = MapCameraEvent::query()->create([
            'map_camera_id' => $mapCamera->id,
            'incident_id' => $incident?->id,
            'map_id' => $mapCamera->map_id,
            'map_connection_id' => $mapCamera->map_connection_id,
            'signature_id' => $mapCamera->signature_id,
            'kind' => $data['kind'],
            'strength' => (int) ($data['strength'] ?? 0),
            'while_playing' => (bool) ($data['while_playing'] ?? false),
            'clip_path' => $clip !== null && self::roomForClips() ? $clip->storeAs($folder, Str::uuid()->toString().self::clipExtension($clip), self::DISK) : null,
            'still_path' => $still !== null ? $still->storeAs($folder, Str::uuid()->toString().'.jpg', self::DISK) : null,
            // 30 Dec: nothing to answer: it says whether the hole is watched.
            'state' => $friendly || $sight ? 'confirmed' : 'new',
            'side' => $friendly ? 'friendly' : null,
            'map_connection_jump_id' => $jump?->id,
            'happened_at' => $happened,
            'expires_at' => now()->addHours((int) config('cameras.clip_hours')),
        ]);
        $mapCamera->fill(['last_seen_at' => now()]);
        if ($sight) {
            $mapCamera->blind_since = $data['kind'] === 'blind' ? now()->toImmutable() : null;
        }
        $mapCamera->save();
        if ($sight) {
            CamerasChangedEvent::dispatch($mapCamera->map_id);
        }
        if ($friendly) {
            return response()->json(['id' => $event->id, 'friendly' => true], 201);
        }
        CameraActivityEvent::dispatch(
            $mapCamera->map_id,
            $event->id,
            $mapCamera->id,
            $mapCamera->name,
            $mapCamera->map_connection_id,
            $mapCamera->map_solarsystem_id,
            $mapCamera->signature_id,
            $event->kind,
            $event->happened_at->toIso8601String(),
            (string) ($data['heard_by'] ?? 'picture'),
        );
        // 29 Dec: a jump that isn't ours may be a visitor leaving or coming back.
        // 30 Dec: and a hole nobody sees is a way out again.
        if ($event->kind === 'activation' || $sight) {
            IntelChangedEvent::dispatch($mapCamera->map_id);
        }

        return response()->json(['id' => $event->id], 201);
    }

    /**
     * The clip (and still) come a few seconds after the event itself, so the map's popup
     * doesn't wait for the recording: the camera's page sends them here once it has them.
     */
    public function attach(Request $request, MapCameraEvent $mapCameraEvent): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $camera = $mapCameraEvent->loadMissing('camera')->camera;
        abort_unless($camera->user_id === $user->id, 403);
        $maxKb = (int) config('cameras.max_clip_kb');
        $request->validate([
            'clip' => ['sometimes', 'file', 'max:'.$maxKb, 'mimetypes:video/webm,video/mp4,video/x-matroska,application/octet-stream'],
            'still' => ['sometimes', 'file', 'max:'.$maxKb, 'mimes:jpg,jpeg,png,webp'],
        ]);
        $folder = 'camera-events/'.$camera->map_id;
        foreach (['clip', 'still'] as $which) {
            $file = $request->file($which);
            if ($file === null || ($which === 'clip' && ! self::roomForClips())) {
                continue;
            }
            $column = $which.'_path';
            $old = $mapCameraEvent->{$column};
            $mapCameraEvent->{$column} = $file->storeAs($folder, Str::uuid()->toString().($which === 'clip' ? self::clipExtension($file) : '.jpg'), self::DISK);
            if (is_string($old)) {
                Storage::disk(self::DISK)->delete($old);
            }
        }
        $mapCameraEvent->save();
        CamerasChangedEvent::dispatch($camera->map_id);

        return response()->json(['id' => $mapCameraEvent->id]);
    }

    /**
     * Patch 62e: whether clips still fit under cameras.max_storage_mb (all maps together).
     */
    private static function roomForClips(): bool
    {
        $disk = Storage::disk(self::DISK);
        $used = 0;
        foreach ($disk->allFiles('camera-events') as $file) {
            $used += $disk->size($file);
        }

        return $used < (int) config('cameras.max_storage_mb') * 1024 * 1024;
    }

    /**
     * A member confirms (optionally with the jump they just logged) or dismisses an event.
     */
    public function update(Request $request, MapCameraEvent $mapCameraEvent): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $map = $mapCameraEvent->loadMissing('camera.map')->camera->map;
        abort_unless($user->can('update', $map), 403);
        $data = $request->validate([
            'state' => ['required', Rule::in(['confirmed', 'dismissed', 'new'])],
            'ship_class' => ['sometimes', 'nullable', Rule::in(['frigate', 'destroyer', 'cruiser', 'battlecruiser', 'battleship', 'industrial', 'capital', 'typed'])],
            'side' => ['sometimes', 'nullable', Rule::in(['hostile', 'friendly'])],
            'map_connection_jump_id' => ['sometimes', 'nullable', 'integer'],
        ]);
        if (isset($data['map_connection_jump_id'])) {
            $jump = MapConnectionJump::query()->where('map_id', $map->id)->find($data['map_connection_jump_id']);
            abort_unless($jump instanceof MapConnectionJump, 422);
        }
        $mapCameraEvent->fill($data + ['handled_by_user_id' => $user->id])->save();
        // Patch 62p: answering an incident answers everything in it.
        if ($mapCameraEvent->incident_id === null) {
            MapCameraEvent::query()->where('incident_id', $mapCameraEvent->id)->update(['state' => $mapCameraEvent->state, 'handled_by_user_id' => $user->id]);
        }

        return response()->json(['state' => $mapCameraEvent->state]);
    }

    /**
     * Patch 62m: "Not a jump" for many at once (the wall's "Dismiss all shown"): only ones still
     * waiting for an answer, only on this map.
     */
    public function dismiss(Request $request, Map $map): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->can('update', $map), 403);
        $data = $request->validate([
            'ids' => ['required', 'array', 'max:500'],
            'ids.*' => ['integer'],
        ]);
        $count = MapCameraEvent::query()
            ->where('map_id', $map->id)
            ->where('state', 'new')
            ->where(fn ($query) => $query->whereIn('id', $data['ids'])->orWhereIn('incident_id', $data['ids']))
            ->update(['state' => 'dismissed', 'handled_by_user_id' => $user->id]);

        return response()->json(['dismissed' => $count]);
    }

    /** The clip or still, for members and the guests whose link the camera allows. */
    private static function clipExtension(UploadedFile $clip): string
    {
        return $clip->getMimeType() === 'video/mp4' ? '.mp4' : '.webm';
    }

    public function file(Request $request, MapCameraEvent $mapCameraEvent, string $which): StreamedResponse
    {
        abort_unless(in_array($which, ['clip', 'still'], true), 404);
        $camera = $mapCameraEvent->loadMissing('camera.map')->camera;
        $map = $camera->map;
        $user = $request->user();
        $member = $user instanceof User && $user->can('update', $map);
        if (! $member) {
            $token = session("map_share_token_{$map->id}");
            $link = is_string($token) && $token !== '' ? $map->shareLinks()->where('kind', 'map')->where('token', $token)->live()->first() : null;
            abort_unless($link instanceof MapShareLink && in_array($link->id, $camera->guest_share_link_ids ?? [], true), 403);
        }
        $path = $which === 'clip' ? $mapCameraEvent->clip_path : $mapCameraEvent->still_path;
        abort_unless(is_string($path) && Storage::disk(self::DISK)->exists($path), 404);

        return Storage::disk(self::DISK)->response($path, null, [
            // 28 Dec: the app's own clips are MP4, a browser's are WebM.
            'Content-Type' => $which === 'still' ? 'image/jpeg' : (str_ends_with($path, '.mp4') ? 'video/mp4' : 'video/webm'),
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }
}
