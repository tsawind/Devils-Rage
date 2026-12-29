<?php

declare(strict_types=1);

namespace App\Support;

use App\Actions\MapRageRoll\NewStaticAction;
use App\Models\Map;
use App\Models\MapConnection;
use App\Models\MapSolarsystem;
use App\Models\Signature;
use App\Models\Wormhole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Patch 36: chain memory. Clears hide systems instead of deleting them; a
 * hidden system never holds a name (its alias gets a "~hhmm" stamp), comes
 * back as it was when someone reconnects to it within 27 h, and loses its
 * name after that. Every number of the plan lives here.
 */
final class ChainMemory
{
    /** A wormhole signature is deleted this long after it was created. */
    public const int WORMHOLE_SIGNATURE_LIFETIME_HOURS = 27;

    /** A hidden system keeps its name (and comes back as it was) this long. */
    public const int HIDDEN_NAME_KEPT_HOURS = 27;

    /** Other signatures (data, relic, gas, ore, combat…) are kept this long. */
    public const int SIGNATURE_LIFETIME_DAYS = 30;

    /** Patch 39: what separates a name from its stamp ("A1~1958"); was "@" before patch 39. */
    public const string STAMP = '~';

    /**
     * The name without its stamp: "A1~1958" → "A1".
     */
    public static function plainAlias(?string $alias): ?string
    {
        if ($alias === null) {
            return null;
        }

        $plain = mb_trim(explode(self::STAMP, $alias, 2)[0]);

        return $plain === '' ? null : $plain;
    }

    public static function isStamped(?string $alias): bool
    {
        return $alias !== null && str_contains($alias, self::STAMP);
    }

    /**
     * Systems that are never hidden by an automatic hide (cleanup, rage roll):
     * the map's home, pinned systems, the rally point, the system being rage
     * rolled and rage (combat) homes.
     */
    public static function isProtected(Map $map, MapSolarsystem $system): bool
    {
        return self::isAlwaysKept($map, $system)
            || $system->combat_home
            || ($map->rally_solarsystem_id !== null && $map->rally_solarsystem_id === $system->solarsystem_id)
            || ($map->rage_roll_solarsystem_id !== null && $map->rage_roll_solarsystem_id === $system->solarsystem_id);
    }

    /**
     * Systems no clear ever hides: the map's home and pinned systems.
     */
    public static function isAlwaysKept(Map $map, MapSolarsystem $system): bool
    {
        return $system->pinned || $map->home_solarsystem_id === $system->solarsystem_id;
    }

    /**
     * The stamp every system about to be hidden gets: the EVE time (UTC, "Hi")
     * its chain's first system was added to the map. A system's chain start is
     * the system with the shortest name it lies under ("A" for "A12"), looked
     * for among the systems being hidden and the rest of the map.
     *
     * @param  Collection<int, MapSolarsystem>  $hiding
     * @param  Collection<int, MapSolarsystem>  $others  the map's other (visible) systems
     * @return array<int, string> map solarsystem id → stamp ("1958")
     */
    public static function stampsFor(Collection $hiding, Collection $others): array
    {
        $candidates = $hiding->merge($others)
            ->filter(fn (MapSolarsystem $system): bool => $system->alias !== null && ! self::isStamped($system->alias))
            ->sortBy(fn (MapSolarsystem $system): int => mb_strlen((string) $system->alias))
            ->values();

        $stamps = [];
        foreach ($hiding as $system) {
            if ($system->alias === null || self::isStamped($system->alias)) {
                continue;
            }

            $name = mb_strtoupper(mb_trim($system->alias));
            $root = $candidates->first(fn (MapSolarsystem $candidate): bool => NewStaticAction::isInChain($name, mb_strtoupper(mb_trim((string) $candidate->alias)))) ?? $system;

            $stamps[$system->id] = self::stampOf($root);
        }

        return $stamps;
    }

    public static function stampOf(MapSolarsystem $system): string
    {
        return $system->created_at->utc()->format('Hi');
    }

    /**
     * Whether a plain name is free on the map: no visible system holds it, and
     * no unjumped hole in a visible system has it locked.
     */
    public static function isNameFree(int $map_id, string $plain, ?int $except_id = null): bool
    {
        $name = mb_strtoupper($plain);

        $taken_by_system = MapSolarsystem::query()
            ->where('map_id', $map_id)
            ->when($except_id !== null, fn ($query) => $query->whereKeyNot($except_id))
            ->whereRaw('UPPER(alias) = ?', [$name])
            ->exists();

        if ($taken_by_system) {
            return false;
        }

        return ! Signature::query()
            ->whereNull('map_connection_id')
            ->whereRaw('UPPER(alias) = ?', [$name])
            ->whereHas('mapSolarsystem', fn ($query) => $query
                ->where('map_id', $map_id)
                ->when($except_id !== null, fn ($inner) => $inner->whereKeyNot($except_id)))
            ->exists();
    }

    /**
     * 29 Dec: whether a name reads as part of a chain that is another one by now: "B16" from
     * yesterday's Bravo, with today's Bravo on the map. It keeps its stamp then ("B16~1635").
     */
    private static function isOthersChain(MapSolarsystem $system, string $plain, string $stamp): bool
    {
        $name = mb_strtoupper($plain);

        return MapSolarsystem::query()
            ->where('map_id', $system->map_id)
            ->whereKeyNot($system->id)
            ->whereNotNull('alias')
            ->get()
            ->contains(fn (MapSolarsystem $other): bool => ! self::isStamped($other->alias)
                && NewStaticAction::isInChain($name, mb_strtoupper(mb_trim((string) $other->alias)))
                && self::stampOf($other) !== $stamp);
    }

    /**
     * Bring a hidden system back onto the map, as it was: within 27 h it keeps
     * its name (the stamp drops when the plain name is still free); later it
     * comes back with no name and gets a fresh one.
     *
     * @return bool whether it came back with its old name
     */
    public static function unhide(MapSolarsystem $system): bool
    {
        if (! $system->isHidden()) {
            return $system->alias !== null;
        }

        $kept_name = $system->hidden_at !== null
            && $system->hidden_at->greaterThan(CarbonImmutable::now()->subHours(self::HIDDEN_NAME_KEPT_HOURS));

        $alias = $kept_name ? $system->alias : null;
        $stamp = self::isStamped($system->alias) ? explode(self::STAMP, (string) $system->alias, 2)[1] : null;
        $plain = self::plainAlias($alias);

        if ($kept_name && $stamp !== null && $plain !== null
            && self::isNameFree($system->map_id, $plain, $system->id)
            && ! self::isOthersChain($system, $plain, $stamp)) {
            $alias = $plain;
            self::unstampSignatures($system, $stamp);
        }

        if (! $kept_name) {
            self::forgetSignatureNames($system);
        }

        $system->forceFill(['hidden_at' => null, 'alias' => $alias])->save();

        return $alias !== null;
    }

    /**
     * Numbers locked on a hidden system's holes lose their stamp with it.
     */
    private static function unstampSignatures(MapSolarsystem $system, string $stamp): void
    {
        Signature::query()
            ->where('map_solarsystem_id', $system->id)
            ->where('alias', 'like', '%'.self::STAMP.$stamp)
            ->get()
            ->each(fn (Signature $signature) => $signature->update(['alias' => self::plainAlias($signature->alias)]));
    }

    /**
     * After 27 h hidden the names go: numbers locked on its holes too.
     */
    public static function forgetSignatureNames(MapSolarsystem $system): void
    {
        Signature::query()
            ->where('map_solarsystem_id', $system->id)
            ->where('alias', 'like', '%'.self::STAMP.'%')
            ->update(['alias' => null]);
    }

    /**
     * Patch 37: a system that came back with nothing remembered beyond it lets go of its old
     * name: the system's alias and its unjumped holes' names that came from it ("A0~1917",
     * "ALPHA1"). Names typed on holes that don't come from the old name stay.
     */
    /**
     * @param  list<int>  $stamped_signature_ids  its holes that carried the old stamp while it was hidden
     */
    public static function dropOldName(MapSolarsystem $system, array $stamped_signature_ids = []): void
    {
        $plain = mb_strtoupper((string) self::plainAlias($system->alias));

        Signature::query()
            ->where('map_solarsystem_id', $system->id)
            ->whereNull('map_connection_id')
            ->whereNotNull('alias')
            ->get()
            ->filter(fn (Signature $signature): bool => self::isStamped($signature->alias)
                || in_array($signature->id, $stamped_signature_ids, true)
                || ($plain !== '' && str_starts_with(mb_strtoupper((string) $signature->alias), $plain)))
            ->each(fn (Signature $signature) => $signature->update(['alias' => null]));

        $system->forceFill(['alias' => null])->save();
    }

    /** Connection columns not copied when a remembered pipe comes back. */
    private const array NOT_REMEMBERED = ['id', 'map_id', 'from_map_solarsystem_id', 'to_map_solarsystem_id', 'updated_at', 'from_memory'];

    /**
     * Patch 37: before a clear deletes the pipes, remember the ones between two
     * systems that are both being hidden, on both ends, so a reconnect to any
     * of them brings the whole old chain back.
     *
     * @param  list<int>  $hiding_ids
     * @param  list<int>  $connection_ids  the pipes touching the systems being hidden
     * @return array<int, list<array{peer: int, outgoing: bool, attributes: array<string, mixed>, signature_ids: list<int>}>>
     */
    public static function rememberLinks(array $hiding_ids, array $connection_ids): array
    {
        if ($connection_ids === []) {
            return [];
        }

        $memory = [];
        $connections = MapConnection::query()
            ->whereIn('id', $connection_ids)
            ->whereIn('from_map_solarsystem_id', $hiding_ids)
            ->whereIn('to_map_solarsystem_id', $hiding_ids)
            ->get();

        foreach ($connections as $connection) {
            $attributes = $connection->getAttributes();
            $from = (int) $attributes['from_map_solarsystem_id'];
            $to = (int) $attributes['to_map_solarsystem_id'];
            $kept = array_diff_key($attributes, array_flip(self::NOT_REMEMBERED));
            $signature_ids = Signature::query()
                ->where('map_connection_id', $connection->id)
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();

            $memory[$from][] = ['peer' => $to, 'outgoing' => true, 'attributes' => $kept, 'signature_ids' => $signature_ids];
            $memory[$to][] = ['peer' => $from, 'outgoing' => false, 'attributes' => $kept, 'signature_ids' => $signature_ids];
        }

        return $memory;
    }

    /** A hole of a type nobody knows: most live 16 or 24 hours. */
    private const int UNKNOWN_LIFE_HOURS = 24;

    /** What EVE says is left at the most when a hole is marked EOL / critical. */
    private const int EOL_LEFT_HOURS = 4;

    private const int CRITICAL_LEFT_HOURS = 1;

    /**
     * 29 Dec (Tsa jumped Delta and got yesterday's "B16" with five dead holes): the remembered
     * pipes that can still be open, by the hole type's life and by when they were marked EOL.
     *
     * @return list<array{peer: int, outgoing: bool, attributes: array<string, mixed>, signature_ids: list<int>}>
     */
    public static function openLinks(MapSolarsystem $system): array
    {
        return array_values(array_filter($system->memory_links ?? [], self::canStillBeOpen(...)));
    }

    /**
     * @param  array{peer: int, outgoing: bool, attributes: array<string, mixed>, signature_ids: list<int>}  $link
     */
    private static function canStillBeOpen(array $link): bool
    {
        $now = CarbonImmutable::now();
        $at = fn (string $column): ?CarbonImmutable => filled($link['attributes'][$column] ?? null) ? CarbonImmutable::parse((string) $link['attributes'][$column]) : null;

        if ($at('critical_since')?->addHours(self::CRITICAL_LEFT_HOURS)->lessThan($now) || $at('eol_since')?->addHours(self::EOL_LEFT_HOURS)->lessThan($now)) {
            return false;
        }

        $created = $at('created_at');
        if (! $created instanceof CarbonImmutable) {
            return true;
        }

        $wormhole_ids = Signature::query()->whereIn('id', $link['signature_ids'])->whereNotNull('wormhole_id')->pluck('wormhole_id')
            ->push($link['attributes']['wormhole_id'] ?? null)
            ->filter();
        $seconds = (int) Wormhole::query()->whereKey($wormhole_ids->all())->max('maximum_lifetime');

        return $created->addSeconds($seconds > 0 ? $seconds : self::UNKNOWN_LIFE_HOURS * 3600)->greaterThan($now);
    }

    /**
     * Patch 37: a cleared system came back (someone reconnected to it). The
     * rest of its old chain, still hidden and remembered, comes back with it,
     * moved along with it, and its old pipes return faded ("from memory")
     * until someone jumps, marks or checks them.
     *
     * @param  array{0: int, 1: int}  $moved_by  how far the system came back from where it was (x, y)
     * @return array{systems: list<int>, connections: list<int>} what else came back
     */
    public static function restoreChain(MapSolarsystem $root, array $moved_by = [0, 0]): array
    {
        $systems = [];
        $connections = [];
        $queue = [$root];
        $oldest = CarbonImmutable::now()->subHours(self::HIDDEN_NAME_KEPT_HOURS);

        while ($queue !== []) {
            $system = array_shift($queue);

            foreach (self::openLinks($system) as $link) {
                $peer = MapSolarsystem::withHidden()
                    ->where('map_id', $system->map_id)
                    ->whereKey($link['peer'])
                    ->first();
                if (! $peer instanceof MapSolarsystem) {
                    continue;
                }

                if ($peer->isHidden()) {
                    if ($peer->hidden_at === null || $peer->hidden_at->lessThan($oldest)) {
                        continue;
                    }
                    self::unhide($peer);
                    $peer->forceFill([
                        'position_x' => (int) $peer->position_x + $moved_by[0],
                        'position_y' => (int) $peer->position_y + $moved_by[1],
                    ])->save();
                    $systems[] = (int) $peer->id;
                    $queue[] = $peer;
                }

                $connection_id = self::restoreLink($system, $peer, $link);
                if ($connection_id !== null) {
                    $connections[] = $connection_id;
                }
            }

            if ($system->memory_links !== null) {
                $system->forceFill(['memory_links' => null])->saveQuietly();
            }
        }

        return ['systems' => $systems, 'connections' => $connections];
    }

    /**
     * @param  array{peer: int, outgoing: bool, attributes: array<string, mixed>, signature_ids: list<int>}  $link
     * @return int|null the pipe put back (null: it was already there)
     */
    private static function restoreLink(MapSolarsystem $system, MapSolarsystem $peer, array $link): ?int
    {
        $from = $link['outgoing'] ? (int) $system->id : (int) $peer->id;
        $to = $link['outgoing'] ? (int) $peer->id : (int) $system->id;

        $exists = MapConnection::query()
            ->where('map_id', $system->map_id)
            ->where(fn ($query) => $query
                ->where(fn ($pair) => $pair->where('from_map_solarsystem_id', $from)->where('to_map_solarsystem_id', $to))
                ->orWhere(fn ($pair) => $pair->where('from_map_solarsystem_id', $to)->where('to_map_solarsystem_id', $from)))
            ->exists();
        if ($exists) {
            return null;
        }

        $connection = new MapConnection;
        $connection->forceFill([
            ...$link['attributes'],
            'map_id' => $system->map_id,
            'from_map_solarsystem_id' => $from,
            'to_map_solarsystem_id' => $to,
            'from_memory' => true,
        ]);
        $connection->saveQuietly();

        if ($link['signature_ids'] !== []) {
            Signature::query()
                ->whereIn('id', $link['signature_ids'])
                ->whereIn('map_solarsystem_id', [$from, $to])
                ->whereNull('map_connection_id')
                ->update(['map_connection_id' => $connection->id]);
            Signature::query()->where('map_connection_id', $connection->id)->get()->each(CameraPilots::followHole(...));
        }

        return (int) $connection->id;
    }
}
