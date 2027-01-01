<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Character;
use App\Models\CharacterStatus;
use App\Models\Map;
use App\Models\MapCamera;
use App\Models\MapCameraEvent;
use App\Models\MapSolarsystem;
use App\Models\MapVisitor;
use App\Models\Signature;
use App\Models\Type;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * 29 Dec (Tsa: "figure out if he is in here, or went another way out, or is out in Delta chain"):
 * puts together every D-scan and combat scan of a system with the jumps the cameras saw on its
 * holes. It only says what the scans and cameras say: a hole nobody watched stays a way out.
 */
final class VisitorTracker
{
    private const int SHIP_CATEGORY = 6;

    /** Shown this long after they were last seen. */
    public const int SHOW_HOURS = 12;

    /** More strangers than this on one scan is a fleet, not visitors to follow one by one. */
    private const int FLEET = 12;

    private const int KEEP_SIGHTINGS = 60;

    /** How far back the strangers seen at home go. */
    public const int HOME_DAYS = 30;

    private const int HOME_SHOWN = 40;

    /** Two cameras on one hole see the same jump this close together. */
    private const int SAME_JUMP_SECONDS = 10;

    /** A D-scan copied in EVE: who is on it, and who no longer is. */
    public static function dscan(MapSolarsystem $system, string $body, ?string $by): void
    {
        $rows = [];
        foreach (preg_split('~\R~', $body) ?: [] as $line) {
            $columns = array_map(trim(...), explode("\t", $line));
            if (count($columns) >= 4 && ctype_digit($columns[0])) {
                array_shift($columns);
            }
            if (count($columns) >= 3 && $columns[1] !== '') {
                $rows[] = [mb_substr($columns[0], 0, 120), $columns[1]];
            }
        }
        self::record($system, $rows, $by, true);
    }

    /**
     * Probe scanner results: "ABC-123, Ship, Expedition Frigate, Prospect, 100.0%". They name the
     * type, not the ship, and a ship that isn't there may just not be scanned down.
     */
    public static function combatScan(MapSolarsystem $system, string $body, ?string $by): void
    {
        $rows = [];
        foreach (preg_split('~\R~', $body) ?: [] as $line) {
            $columns = array_map(trim(...), explode("\t", $line));
            if (count($columns) >= 4 && mb_strtolower($columns[1]) === 'ship' && $columns[3] !== '') {
                $rows[] = ['', $columns[3]];
            }
        }
        self::record($system, $rows, $by, false);
    }

    /**
     * 31 Dec: a pilot's ship linked in chat and copied: "Proizvodilka Denson (Helios)". The name
     * goes on that ship here; without a scan of it before, the link itself is the sighting.
     */
    public static function namePilot(MapSolarsystem $system, string $text, ?string $by): ?MapVisitor
    {
        if (preg_match("~^([\\p{L}\\p{N}][\\p{L}\\p{N} '.-]{2,36}) \\(([^()]{2,60})\\)$~u", mb_trim($text), $m) !== 1) {
            return null;
        }
        [, $pilot, $type] = $m;
        $isShip = Type::query()->where('name', $type)->whereHas('group', fn ($query) => $query->where('category_id', self::SHIP_CATEGORY))->exists();
        if (! $isShip || Character::query()->where('name', $pilot)->exists()) {
            return null;
        }
        $here = MapVisitor::query()
            ->where('map_id', $system->map_id)
            ->where('ship_type', $type)
            ->where('last_solarsystem_id', $system->solarsystem_id)
            ->where('ours', false)
            ->where('last_seen_at', '>', now()->subHours(self::SHOW_HOURS))
            ->latest('last_seen_at')
            ->get();
        $visitor = $here->first(fn (MapVisitor $visitor): bool => mb_strtolower((string) $visitor->pilot_name) === mb_strtolower($pilot))
            ?? $here->first(fn (MapVisitor $visitor): bool => $visitor->pilot_name === null)
            ?? new MapVisitor(['map_id' => $system->map_id, 'ship_name' => '', 'ship_type' => $type, 'sightings' => []]);
        $visitor->fill(['pilot_name' => $pilot]);
        if (! $visitor->exists) {
            $visitor->fill(['last_solarsystem_id' => $system->solarsystem_id, 'last_seen_at' => now()]);
            self::note($visitor, $system->solarsystem_id, $by, true);
        }
        $visitor->save();

        return $visitor;
    }

    /**
     * @param  list<array{0: string, 1: string}>  $rows  name and type
     */
    private static function record(MapSolarsystem $system, array $rows, ?string $by, bool $complete): void
    {
        // Known space is full of strangers.
        if ($system->solarsystem_id < 31_000_000 || $system->solarsystem_id >= 32_000_000) {
            return;
        }
        $ships = self::strangers($rows, $system->solarsystem_id);
        $known = MapVisitor::query()->where('map_id', $system->map_id)->whereIn('ship_type', array_unique(array_column($ships, 1)))->latest('last_seen_at')->get();
        $seen = [];
        foreach ($ships as [$name, $type]) {
            $visitor = self::match($known, $name, $type, $system->solarsystem_id, $seen);
            if (! $visitor instanceof MapVisitor) {
                if (count($ships) > self::FLEET) {
                    continue;
                }
                $visitor = new MapVisitor(['map_id' => $system->map_id, 'ship_name' => $name, 'ship_type' => $type, 'pilot_name' => self::pilotOf($name, $type), 'sightings' => []]);
                $known->push($visitor);
            }
            if ($visitor->ship_name === '' && $name !== '') {
                $visitor->fill(['ship_name' => $name, 'pilot_name' => $visitor->pilot_name ?? self::pilotOf($name, $type)]);
            }
            $visitor->fill(['last_solarsystem_id' => $system->solarsystem_id, 'last_seen_at' => now()]);
            self::note($visitor, $system->solarsystem_id, $by, true);
            $seen[] = $visitor->id;
        }
        if (! $complete) {
            return;
        }
        $missing = MapVisitor::query()
            ->where('map_id', $system->map_id)
            ->where('last_solarsystem_id', $system->solarsystem_id)
            ->where('last_seen_at', '>', now()->subHours(self::SHOW_HOURS))
            ->whereNotIn('id', $seen)
            ->get();
        foreach ($missing as $visitor) {
            self::note($visitor, $system->solarsystem_id, $by, false);
        }
    }

    /**
     * The ships on the scan that none of our characters fly.
     *
     * @param  list<array{0: string, 1: string}>  $rows
     * @return list<array{0: string, 1: string}>
     */
    private static function strangers(array $rows, int $solarsystemId): array
    {
        $types = Type::query()->whereIn('name', array_unique(array_column($rows, 1)))
            ->whereHas('group', fn ($query) => $query->where('category_id', self::SHIP_CATEGORY))
            ->pluck('name', 'id');
        $ours = CharacterStatus::query()->whereIn('ship_type_id', $types->keys()->all())->get(['ship_name', 'ship_type_id', 'solarsystem_id', 'is_online']);
        $strangers = [];
        foreach ($rows as [$name, $type]) {
            $mine = $ours->contains(fn (CharacterStatus $status): bool => $types->get($status->ship_type_id) === $type
                && ($name === '' ? $status->is_online && $status->solarsystem_id === $solarsystemId : mb_strtolower(mb_trim((string) $status->ship_name)) === mb_strtolower($name)));
            if ($types->contains($type) && ! $mine) {
                $strangers[] = [$name, $type];
            }
        }

        return array_values(array_unique($strangers, SORT_REGULAR));
    }

    /**
     * The visitor this ship is: the same name and type, or (one side without a name) the only one
     * of its type last seen in this system.
     *
     * @param  Collection<int, MapVisitor>  $known
     * @param  list<int>  $taken
     */
    private static function match(Collection $known, string $name, string $type, int $solarsystemId, array $taken): ?MapVisitor
    {
        $sameType = $known->filter(fn (MapVisitor $visitor): bool => $visitor->ship_type === $type && ! in_array($visitor->id, $taken, true));
        $exact = $name === '' ? null : $sameType->first(fn (MapVisitor $visitor): bool => mb_strtolower($visitor->ship_name) === mb_strtolower($name));
        if ($exact instanceof MapVisitor) {
            return $exact;
        }
        $here = $sameType->filter(fn (MapVisitor $visitor): bool => ! $visitor->ours
            && $visitor->last_solarsystem_id === $solarsystemId
            && $visitor->last_seen_at->gt(now()->subHours(self::SHOW_HOURS))
            && ($name === '' || $visitor->ship_name === ''));

        return $here->count() === 1 ? $here->first() : null;
    }

    /** "Charine Saissore's Prospect": a ship nobody renamed says whose it is. */
    private static function pilotOf(string $name, string $type): ?string
    {
        return preg_match("~^(.{3,37})['’]s ".preg_quote($type, '~').'$~iu', $name, $m) === 1 ? $m[1] : null;
    }

    private static function note(MapVisitor $visitor, int $solarsystemId, ?string $by, bool $seen): void
    {
        $sightings = $visitor->sightings;
        // The same again a moment later (a scan copied twice) isn't another line.
        $last = $sightings === [] ? null : $sightings[count($sightings) - 1];
        if ($last !== null && $last['seen'] === $seen && $last['system'] === $solarsystemId && $last['by'] === $by && CarbonImmutable::parse($last['at'])->gt(now()->subMinute())) {
            array_pop($sightings);
        }
        $sightings[] = ['at' => now()->toIso8601String(), 'seen' => $seen, 'system' => $solarsystemId, 'by' => $by];
        $visitor->fill(['sightings' => array_slice($sightings, -self::KEEP_SIGHTINGS)])->save();
    }

    /**
     * Everyone seen lately and where they must be by now.
     *
     * @return list<array<string, mixed>>
     */
    public static function board(Map $map): array
    {
        $visitors = MapVisitor::query()
            ->where('map_id', $map->id)
            ->where('ours', false)
            ->where('last_seen_at', '>', now()->subHours(self::SHOW_HOURS))
            ->latest('last_seen_at')
            ->limit(30)
            ->get();
        if ($visitors->isEmpty()) {
            return [];
        }
        $systems = $map->mapSolarsystems()->with('solarsystem:id,name')->get()->keyBy('solarsystem_id');
        $doors = self::doors($map, $systems);
        $since = $visitors->min('last_seen_at');
        $events = MapCameraEvent::query()
            ->where('map_id', $map->id)
            ->where('kind', 'activation')
            ->where('state', '!=', 'dismissed')
            ->where(fn ($query) => $query->whereNull('side')->orWhere('side', '!=', 'friendly'))
            ->where('happened_at', '>', $since)
            ->oldest('happened_at')
            ->get(['id', 'map_connection_id', 'signature_id', 'happened_at']);
        $cameras = MapCamera::query()
            ->where('map_id', $map->id)
            ->where('detect', true)
            ->whereIn('status', ['starting', 'live', 'standby'])
            ->where('last_seen_at', '>', now()->subSeconds((int) config('cameras.stale_seconds')))
            ->whereNotNull('pinned_at')
            ->get(['id', 'map_connection_id', 'signature_id', 'pinned_at']);

        $typeIds = Type::query()->whereIn('name', $visitors->pluck('ship_type')->unique()->all())->pluck('id', 'name');

        return $visitors->map(function (MapVisitor $visitor) use ($systems, $doors, $events, $cameras, $typeIds): array {
            $system = $systems->get($visitor->last_solarsystem_id);
            $watched = [];
            $open = [];
            $crossings = [];
            foreach ($system instanceof MapSolarsystem ? ($doors[$system->id] ?? []) : [] as $door) {
                $onDoor = fn (MapCamera|MapCameraEvent $row): bool => $door['connection'] !== null ? $row->map_connection_id === $door['connection'] : $row->signature_id === $door['signature'];
                $from = $cameras->filter($onDoor)->min('pinned_at');
                if ($from !== null && $from->lte($visitor->last_seen_at)) {
                    $watched[] = $door['name'];
                } else {
                    $open[] = ['name' => $door['name'], 'watched_since' => $from?->toIso8601String()];
                }
                $before = null;
                foreach ($events->filter($onDoor)->filter(fn (MapCameraEvent $event): bool => $event->happened_at->gt($visitor->last_seen_at)) as $event) {
                    if ($before === null || $before->diffInSeconds($event->happened_at) > self::SAME_JUMP_SECONDS) {
                        $crossings[] = ['at' => $event->happened_at->toIso8601String(), 'door' => $door['name']];
                    }
                    $before = $event->happened_at;
                }
            }
            usort($crossings, fn (array $a, array $b): int => $a['at'] <=> $b['at']);
            $last = $visitor->sightings[count($visitor->sightings) - 1] ?? null;
            $missing = $last !== null && ! $last['seen'] ? $last['at'] : null;

            return [
                'id' => $visitor->id,
                'ship' => $visitor->ship_name,
                'type' => $visitor->ship_type,
                'type_id' => (int) $typeIds->get($visitor->ship_type, 0),
                'pilot' => $visitor->pilot_name,
                'pilot_id' => $visitor->pilot_id,
                'state' => self::state($system instanceof MapSolarsystem, $crossings, $missing !== null),
                'map_solarsystem_id' => $system?->id,
                'system' => self::nameOf($system),
                'seen_at' => $visitor->last_seen_at->toIso8601String(),
                'missing_at' => $missing,
                'crossings' => $crossings,
                'watched' => $watched,
                'open' => $open,
                'sightings' => array_map(fn (array $sighting): array => [...$sighting, 'system' => self::nameOf($systems->get($sighting['system']))], array_reverse(array_slice($visitor->sightings, -12))),
            ];
        })->values()->all();
    }

    /**
     * 31 Dec: everyone who was in the home system in the last month and isn't on the board any
     * more, latest first: someone who logged off in there comes back in the same ship. `left_scan`:
     * the first scan they weren't on; null when nobody scanned in the hours after.
     *
     * @return list<array{id: int, ship: string, type: string, type_id: int, pilot: string|null, pilot_id: int|null, seen_at: string, first_at: string, days: int, left_scan: string|null}>
     */
    public static function atHome(Map $map): array
    {
        if ($map->home_solarsystem_id === null) {
            return [];
        }
        $home = (int) $map->home_solarsystem_id;
        $after = now()->subDays(self::HOME_DAYS);
        $strangers = [];
        $visitors = MapVisitor::query()
            ->where('map_id', $map->id)
            ->where('ours', false)
            ->whereBetween('last_seen_at', [$after, now()->subHours(self::SHOW_HOURS)])
            ->latest('last_seen_at')
            ->limit(400)
            ->get();
        foreach ($visitors as $visitor) {
            $here = array_values(array_filter($visitor->sightings, fn (array $sighting): bool => $sighting['system'] === $home && $after->lt($sighting['at'])));
            $seen = array_values(array_filter($here, fn (array $sighting): bool => $sighting['seen']));
            if ($seen === []) {
                continue;
            }
            $last = $seen[count($seen) - 1]['at'];
            $gone = array_find($here, fn (array $sighting): bool => ! $sighting['seen'] && $sighting['at'] > $last);
            $strangers[] = [
                'id' => $visitor->id,
                'ship' => $visitor->ship_name,
                'type' => $visitor->ship_type,
                'type_id' => 0,
                'pilot' => $visitor->pilot_name,
                'pilot_id' => $visitor->pilot_id,
                'seen_at' => $last,
                'first_at' => $seen[0]['at'],
                'days' => count(array_unique(array_map(fn (array $sighting): string => mb_substr($sighting['at'], 0, 10), $seen))),
                'left_scan' => $gone['at'] ?? null,
            ];
            if (count($strangers) === self::HOME_SHOWN) {
                break;
            }
        }
        $typeIds = Type::query()->whereIn('name', array_unique(array_column($strangers, 'type')))->pluck('id', 'name');

        return array_map(fn (array $stranger): array => [...$stranger, 'type_id' => (int) $typeIds->get($stranger['type'], 0)], $strangers);
    }

    /**
     * here: on the latest scan. crossed: a jump nobody of ours made, through a watched hole.
     * back: an even number of them through one hole. missing: off the scans without such a jump.
     *
     * @param  list<array{at: string, door: string}>  $crossings
     */
    private static function state(bool $onMap, array $crossings, bool $missing): string
    {
        if (! $onMap) {
            return 'elsewhere';
        }
        if ($crossings !== []) {
            $through = $crossings[count($crossings) - 1]['door'];

            return count(array_filter($crossings, fn (array $crossing): bool => $crossing['door'] === $through)) % 2 === 1 ? 'crossed' : 'back';
        }

        return $missing ? 'missing' : 'here';
    }

    /**
     * Each system's holes, jumped and not, named after where they lead.
     *
     * @param  Collection<int, MapSolarsystem>  $systems
     * @return array<int, list<array{connection: int|null, signature: int|null, name: string}>>
     */
    private static function doors(Map $map, Collection $systems): array
    {
        $byId = $systems->keyBy('id');
        $doors = [];
        foreach ($map->mapConnections()->get(['id', 'from_map_solarsystem_id', 'to_map_solarsystem_id']) as $connection) {
            foreach ([[$connection->from_map_solarsystem_id, $connection->to_map_solarsystem_id], [$connection->to_map_solarsystem_id, $connection->from_map_solarsystem_id]] as [$here, $there]) {
                $doors[(int) $here][] = ['connection' => (int) $connection->id, 'signature' => null, 'name' => self::nameOf($byId->get($there)) ?? '?'];
            }
        }
        $holes = Signature::query()
            ->whereIn('map_solarsystem_id', $byId->keys()->all())
            ->whereNull('map_connection_id')
            ->whereRelation('signatureCategory', 'code', \App\Enums\SignatureCategory::Wormhole)
            ->get(['id', 'map_solarsystem_id', 'alias', 'signature_id']);
        foreach ($holes as $hole) {
            $doors[(int) $hole->map_solarsystem_id][] = ['connection' => null, 'signature' => (int) $hole->id, 'name' => $hole->alias ?: mb_strtoupper(mb_substr((string) $hole->signature_id, 0, 3))];
        }

        return $doors;
    }

    private static function nameOf(?MapSolarsystem $system): ?string
    {
        return $system instanceof MapSolarsystem ? ($system->alias ?: $system->solarsystem->name) : null;
    }
}
