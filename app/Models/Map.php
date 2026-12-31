<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AliasScheme;
use App\Enums\MapLayout;
use App\Enums\Permission;
use App\Traits\HasSlug;
use Carbon\CarbonImmutable;
use Context;
use Database\Factories\MapFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

use function sprintf;

/**
 * A player map with solar systems and their connections.
 *
 * @property int $id
 * @property string $name
 * @property bool $is_public
 * @property MapLayout $layout
 * @property bool $allow_layout_override
 * @property bool $constant_width_enabled
 * @property string|null $share_token
 * @property string|null $background_image_path Patch 37: the map's default background
 * @property string|null $background_image_mode
 * @property int|null $home_solarsystem_id
 * @property int|null $rally_solarsystem_id
 * @property int|null $rage_roll_solarsystem_id Patch 35: the system whose static is being rage rolled
 * @property CarbonImmutable|null $rage_roll_started_at
 * @property string|null $rage_roll_started_by
 * @property list<int>|null $rage_roll_targets Solarsystem ids that end the roll when hit
 * @property bool $rage_roll_scanning The roll is also a Rage Scanning session: rage speed for everyone
 * @property CarbonImmutable|null $rage_roll_collapsed_at Patch 57: when the static collapsed (the roll timer counts from it)
 * @property string|null $rage_roll_collapsed_by
 * @property array{alias: string|null, signature_id: string|null, wormhole_id: int|null, signature_type_id: int|null}|null $rage_roll_old_static 30 Dec: the static that collapsed, for the new one's name and type
 * @property string $bookmark_format_wormhole
 * @property string $bookmark_format_kspace
 * @property string $bookmark_format_return
 * @property AliasScheme $bookmark_alias_scheme
 * @property string $bookmark_ignored_alias
 * @property-read string|CarbonImmutable $created_at
 * @property-read string|CarbonImmutable $updated_at
 * @property-read Collection<int,MapSolarsystem> $mapSolarsystems
 * @property-read Collection<int,MapSolarsystemDetails> $mapSolarsystemDetails
 * @property-read Collection<int,MapConnection> $mapConnections
 * @property-read Collection<int,MapAccess> $mapAccessors
 * @property-read Collection<int,MapRouteSolarsystem> $mapRouteSolarsystems
 * @property-read Collection<int,MapIgnoredSolarsystem> $mapIgnoredSolarsystems
 * @property-read Collection<int,MapWebhook> $mapWebhooks
 * @property-read Collection<int,MapWebhookRole> $mapWebhookRoles
 * @property-read Collection<int,MapAlert> $mapAlerts
 * @property-read null|MapUserSetting $mapUserSetting
 * @property-read MapAccess|null $mapOwner
 */
final class Map extends Model
{
    /** @use HasFactory<MapFactory> */
    use HasFactory, HasSlug;

    public function isPubliclyAccessible(): bool
    {
        return $this->is_public || $this->share_token !== null || $this->shareLinks()->where('kind', 'map')->live()->exists();
    }

    /**
     * Patch 37: viewer links (timed or permanent).
     *
     * @return HasMany<MapShareLink, $this>
     */
    public function shareLinks(): HasMany
    {
        return $this->hasMany(MapShareLink::class);
    }

    /**
     * The map solar systems that are part of this map.
     *
     * @return HasMany<MapConnection, $this>
     */
    public function mapConnections(): HasMany
    {
        return $this->hasMany(MapConnection::class, 'map_id');
    }

    /**
     * The chain's wormhole connections as solarsystem id pairs, ready to extend the
     * stargate graph for routing.
     *
     * @return array<int, array{0: int, 1: int}>
     */
    public function wormholeEdges(): array
    {
        return $this->mapConnections()
            ->with(['fromMapSolarsystem:id,solarsystem_id', 'toMapSolarsystem:id,solarsystem_id'])
            ->get()
            ->map(fn (MapConnection $connection): array => [
                $connection->fromMapSolarsystem->solarsystem_id,
                $connection->toMapSolarsystem->solarsystem_id,
            ])
            ->all();
    }

    /**
     * The connections between solar systems in this map.
     *
     * @return HasMany<MapSolarsystem, $this>
     */
    public function mapSolarsystems(): HasMany
    {
        return $this->hasMany(MapSolarsystem::class, 'map_id');
    }

    /**
     * Persistent per-system intel for this map, including systems not currently placed.
     *
     * @return HasMany<MapSolarsystemDetails, $this>
     */
    public function mapSolarsystemDetails(): HasMany
    {
        return $this->hasMany(MapSolarsystemDetails::class, 'map_id');
    }

    /**
     * The access control entries for this map.
     *
     * @return HasMany<MapAccess, $this>
     */
    public function mapAccessors(): HasMany
    {
        return $this->hasMany(MapAccess::class, 'map_id');
    }

    public function mapOwner(): HasOne
    {
        return $this->hasOne(MapAccess::class, 'map_id')
            ->where('is_owner', true);
    }

    /**
     * The route solar systems for this map.
     *
     * @return HasMany<MapRouteSolarsystem, $this>
     */
    public function mapRouteSolarsystems(): HasMany
    {
        return $this->hasMany(MapRouteSolarsystem::class, 'map_id');
    }

    /**
     * The solar systems that should never be auto-mapped on this map.
     *
     * @return HasMany<MapIgnoredSolarsystem, $this>
     */
    public function mapIgnoredSolarsystems(): HasMany
    {
        return $this->hasMany(MapIgnoredSolarsystem::class, 'map_id');
    }

    /**
     * The Discord webhooks configured for this map.
     *
     * @return HasMany<MapWebhook, $this>
     */
    public function mapWebhooks(): HasMany
    {
        return $this->hasMany(MapWebhook::class, 'map_id');
    }

    /**
     * The reusable Discord roles configured for this map.
     *
     * @return HasMany<MapWebhookRole, $this>
     */
    public function mapWebhookRoles(): HasMany
    {
        return $this->hasMany(MapWebhookRole::class, 'map_id');
    }

    /**
     * The alerts configured for this map.
     *
     * @return HasMany<MapAlert, $this>
     */
    public function mapAlerts(): HasMany
    {
        return $this->hasMany(MapAlert::class, 'map_id');
    }

    public function mapUserSettings(): HasMany
    {
        return $this->hasMany(MapUserSetting::class, 'map_id');
    }

    public function mapUserSetting(): HasOne
    {
        return $this->hasOne(MapUserSetting::class, 'map_id')
            ->where('user_id', auth()->id())
            ->ofMany();
    }

    /**
     * Get the user's permission level for this map.
     */
    public function getUserPermission(User $user): ?Permission
    {
        return Context::remember(sprintf('map_%d_user_%d_permission', $this->id, $user->id), function () use ($user): ?Permission {
            $permission = $this->mapAccessors()
                ->notExpired()
                ->whereIn('accessible_id', $user->getAccessibleIds())
                ->orderByRaw("CASE WHEN permission = 'manager' THEN 1 WHEN permission = 'member' THEN 2 WHEN permission = 'viewer' THEN 3 ELSE 4 END")
                ->first()?->permission;

            if ($permission instanceof Permission && $permission->isAtLeast(Permission::Member)) {
                return $permission;
            }

            return $this->hasFullAccessLinkInSession() ? Permission::Member : $permission;
        });
    }

    /**
     * Patch 39: a live Full-access share link opened in this session gives member rights.
     */
    public function hasFullAccessLinkInSession(): bool
    {
        if (! app()->bound('session')) {
            return false;
        }

        $token = session("map_share_token_{$this->id}");

        return is_string($token) && $token !== '' && $this->shareLinks()
            ->where('kind', 'map')
            ->where('token', $token)
            ->where('access', MapShareLink::ACCESS_MEMBER)
            ->live()
            ->exists();
    }

    /**
     * @return array<string, string>
     */
    /**
     * Patch 35: the rage roll in progress (null when nobody is rolling), with the
     * target systems' names for the mapper.
     *
     * @return array{solarsystem_id: int, started_at: string|null, started_by: string|null, scanning: bool, collapsed_at: string|null, collapsed_by: string|null, old_static: array{alias: string|null, signature_id: string|null}|null, targets: list<array{id: int, name: string}>}|null
     */
    public function rageRollState(): ?array
    {
        if ($this->rage_roll_solarsystem_id === null) {
            return null;
        }

        $target_ids = array_map(intval(...), $this->rage_roll_targets ?? []);
        $names = Solarsystem::query()->whereIn('id', $target_ids)->pluck('name', 'id');

        return [
            'solarsystem_id' => $this->rage_roll_solarsystem_id,
            'started_at' => $this->rage_roll_started_at?->toIso8601String(),
            'started_by' => $this->rage_roll_started_by,
            'scanning' => (bool) $this->rage_roll_scanning,
            'collapsed_at' => $this->rage_roll_collapsed_at?->toIso8601String(),
            'collapsed_by' => $this->rage_roll_collapsed_by,
            'old_static' => $this->rage_roll_old_static === null ? null : ['alias' => $this->rage_roll_old_static['alias'], 'signature_id' => $this->rage_roll_old_static['signature_id']],
            'targets' => array_map(
                fn (int $id): array => ['id' => $id, 'name' => (string) ($names[$id] ?? $id)],
                $target_ids,
            ),
        ];
    }

    protected function casts(): array
    {
        return [
            'is_public' => 'boolean',
            'layout' => MapLayout::class,
            'allow_layout_override' => 'boolean',
            'constant_width_enabled' => 'boolean',
            'bookmark_alias_scheme' => AliasScheme::class,
            'rage_roll_started_at' => 'immutable_datetime',
            'rage_roll_collapsed_at' => 'immutable_datetime',
            'rage_roll_targets' => 'array',
            'rage_roll_old_static' => 'array',
            'rage_roll_scanning' => 'boolean',
        ];
    }
}
