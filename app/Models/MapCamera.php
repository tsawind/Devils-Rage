<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Patch 62: a camera: part (or all) of a member's EVE window or screen, streamed through the
 * video relay to members and the guest links it allows. "path" is its name on the relay.
 *
 * @property int $id
 * @property int $map_id
 * @property int|null $user_id
 * @property int|null $character_id
 * @property string|null $owner_name the person (SeAT main), stamped when it starts
 * @property string|null $character_name the character whose window it is
 * @property string $name
 * @property string $kind hole / structure / other / pi / screen
 * @property int|null $map_solarsystem_id
 * @property int|null $map_connection_id
 * @property int|null $signature_id Patch 62b: a hole nobody has jumped yet (moves to its pipe once jumped)
 * @property string $path
 * @property string|null $box_key Patch 62n: the share page's box (sharing it again brings this camera back)
 * @property string $quality
 * @property list<int>|null $guest_share_link_ids
 * @property string $status starting / live / paused / ended
 * @property bool $detect watch for wormhole activations (hole cameras)
 * @property CarbonImmutable|null $last_seen_at
 * @property CarbonImmutable|null $pinned_at 29 Dec: watching the hole it's on now, without a break, since then
 * @property CarbonImmutable|null $blind_since 30 Dec: the hole isn't in its picture since then (the pilot left, or a window covers it)
 * @property int|null $watching_from_id 31 Dec: the system its character watches from
 * @property CarbonImmutable|null $left_at 31 Dec: its character left that system: nothing it sees counts until they're back
 * @property CarbonImmutable|null $ended_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Map $map
 * @property-read User|null $user
 * @property-read MapConnection|null $mapConnection
 * @property-read MapSolarsystem|null $mapSolarsystem
 */
final class MapCamera extends Model
{
    /** Patch 62f: 'watch' = a watch area: not streamed, only reports what it sees (and keeps short clips). */
    public const array KINDS = ['hole', 'structure', 'other', 'pi', 'screen', 'watch'];

    /** Patch 62m: 480p2, the lightest (a whole client you only glance at). */
    public const array QUALITIES = ['480p2', '720p5', '1080p10', '1080p30'];

    /** Patch 62m: 'standby' = on, watching and recording at home, but only streams while someone watches. */
    public const array ON_STATUSES = ['starting', 'live', 'paused', 'standby'];

    protected static function booted(): void
    {
        self::saving(function (MapCamera $camera): void {
            if ($camera->map_connection_id === null && $camera->signature_id === null) {
                $camera->pinned_at = null;
                $camera->blind_since = null;

                return;
            }
            if ($camera->left_at !== null) {
                $camera->pinned_at = null;
                $camera->blind_since = null;

                return;
            }
            $connection = $camera->getOriginal('map_connection_id');
            $signature = $camera->getOriginal('signature_id');
            // A hole that got its pipe is still the same hole.
            $sameHole = ($connection !== null && $connection === $camera->map_connection_id) || ($signature !== null && $signature === $camera->signature_id);
            $seen = $camera->getOriginal('last_seen_at');
            $running = in_array($camera->getOriginal('status'), ['starting', 'live', 'standby'], true)
                && $seen instanceof CarbonImmutable
                && $seen->gt(now()->subSeconds((int) config('cameras.stale_seconds')));
            if (! $sameHole || ! $running) {
                $camera->blind_since = null;
            }
            if ($camera->blind_since !== null) {
                $camera->pinned_at = null;

                return;
            }
            if (! $sameHole || ! $running || $camera->pinned_at === null) {
                $camera->pinned_at = CarbonImmutable::now();
            }
        });
    }

    public static function newPath(): string
    {
        return 'cam-'.Str::lower(Str::random(28));
    }

    /** Live or paused, and checked in recently. */
    public function isOn(): bool
    {
        return in_array($this->status, self::ON_STATUSES, true)
            && $this->last_seen_at !== null
            && $this->last_seen_at->gt(now()->subSeconds((int) config('cameras.stale_seconds')));
    }

    /**
     * @return BelongsTo<Map, $this>
     */
    public function map(): BelongsTo
    {
        return $this->belongsTo(Map::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<MapConnection, $this>
     */
    public function mapConnection(): BelongsTo
    {
        return $this->belongsTo(MapConnection::class);
    }

    /**
     * @return BelongsTo<MapSolarsystem, $this>
     */
    public function mapSolarsystem(): BelongsTo
    {
        return $this->belongsTo(MapSolarsystem::class);
    }

    /**
     * @return HasMany<MapCameraEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(MapCameraEvent::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'guest_share_link_ids' => 'array',
            'detect' => 'boolean',
            'last_seen_at' => 'immutable_datetime',
            'pinned_at' => 'immutable_datetime',
            'blind_since' => 'immutable_datetime',
            'left_at' => 'immutable_datetime',
            'watching_from_id' => 'integer',
            'ended_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
