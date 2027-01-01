<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\WayInRequest;
use App\Models\Character;
use App\Models\Map;
use App\Models\User;
use App\Support\ChainExits;
use App\Support\JumpHull;
use App\Support\JumpPlanner;
use App\Support\PilotJumpFatigue;
use App\Support\PilotJumpSkills;
use App\Support\SystemKills;
use App\Support\WayIn;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * 30 Dec: "Bring a pilot here": how your own pilots in k-space get back into the chain, by
 * gates or with a jump drive (Black Ops, capitals, jump freighters), and how far each one is.
 *
 * @phpstan-import-type TLeg from WayIn
 */
final class WayInController extends Controller
{
    /** Jump Drive Calibration counted when a pilot's skills can't be read. */
    private const int ASSUMED_JDC = 4;

    private const int MAX_LIGHTERS = 12;

    /** @var array<int, array{id: int, name: string, security: float, region_id: int, x: float, y: float, z: float}> read once per request */
    private array $systems = [];

    /** @var array<int, int>|null */
    private ?array $kills = null;

    /** @var iterable<int, Character> your pilots */
    private iterable $others = [];

    /**
     * Your pilots in k-space, each with its nearest exit by gates and, for those online in a
     * jump-drive ship, the nearest place it can jump to an exit from.
     */
    public function index(Map $map, #[CurrentUser] User $user, PilotJumpSkills $pilotJumpSkills): JsonResponse
    {
        Gate::authorize('view', $map);

        $exits = array_filter(ChainExits::of($map), fn (array $exit): bool => $exit['linked']);
        $systems = $this->systems = JumpPlanner::systems();
        $wayIn = new WayIn($systems, JumpPlanner::gates());
        $targets = array_fill_keys(array_keys($exits), 0);
        $byGates = $exits === [] ? null : ['safest' => $wayIn->toNearest($targets, true, true), 'fastest' => $wayIn->toNearest($targets, true, false)];

        $jumpFields = [];
        $pilots = [];
        foreach ($this->pilots($user) as $character) {
            $status = $character->characterStatus;
            $at = (int) ($status->solarsystem_id ?? 0);
            if (! isset($systems[$at])) {
                continue;
            }
            $hull = JumpHull::ofGroup($status?->shipType?->group_id);
            $online = (bool) $status?->is_online;
            $row = [
                'character_id' => $character->id,
                'name' => (string) $character->name,
                'online' => $online,
                'system' => $this->system($at),
                'ship' => $status?->shipType?->name,
                'hull' => $hull?->label,
                'gates' => null,
                'jump' => null,
            ];
            if ($byGates !== null && $online && ($hull === null || $hull->highsec)) {
                $row['gates'] = $this->nearestByGates($wayIn, $byGates, $at, $exits);
            }
            if ($hull !== null && $online && $exits !== []) {
                $jdc = $pilotJumpSkills->levels($character)['jdc'] ?? self::ASSUMED_JDC;
                $key = sprintf('%s:%d:%s', $hull->label, $jdc, $hull->needsHole);
                $jumpFields[$key] ??= $this->jumpField($wayIn, $hull, $hull->range($jdc), $exits);
                $leg = $wayIn->leg($jumpFields[$key]['field'], $at);
                if ($leg !== null) {
                    [$exitId, $ly] = $jumpFields[$key]['exits'][$leg['to']];
                    $row['jump'] = [...$this->short($leg), 'exit' => $this->exit($exits[$exitId]), 'ly' => round($ly, 2)];
                }
            }
            $pilots[] = $row;
        }

        return response()->json(['pilots' => $pilots]);
    }

    /** One pilot to one exit: every way in. */
    public function show(WayInRequest $request, Map $map, #[CurrentUser] User $user, PilotJumpSkills $pilotJumpSkills, PilotJumpFatigue $pilotJumpFatigue): JsonResponse
    {
        Gate::authorize('view', $map);

        $exit = ChainExits::of($map)[$request->integer('to')] ?? null;
        $pilots = $this->pilots($user);
        $this->others = $pilots;
        $character = $pilots->firstWhere('id', $request->integer('character'));
        if ($exit === null || ! $character instanceof Character) {
            return $this->no($exit === null ? 'That system isn’t a k-space exit on this map any more.' : 'That isn’t one of your pilots.');
        }
        $systems = $this->systems = JumpPlanner::systems();
        $status = $character->characterStatus;
        $at = (int) ($status->solarsystem_id ?? 0);
        if (! isset($systems[$at])) {
            return $this->no($at === 0 ? sprintf('The mapper doesn’t know where %s is.', $character->name) : sprintf('%s is in wormhole space: no gates and no jump drive from there.', $character->name));
        }

        $wayIn = new WayIn($systems, JumpPlanner::gates());
        $hull = JumpHull::ofGroup($status?->shipType?->group_id);
        $byGates = null;
        if ($hull === null || $hull->highsec) {
            $byGates = $this->ways($wayIn, [$exit['id'] => 0], $at, true);
        }

        return response()->json([
            'ok' => true,
            'pilot' => ['id' => $character->id, 'name' => $character->name, 'online' => (bool) $status?->is_online, 'ship' => $status?->shipType?->name, 'system' => $this->system($at)],
            'exit' => $this->exit($exit),
            'here' => $at === $exit['id'],
            'linked' => $exit['linked'],
            'fits' => $hull === null ? null : ChainExits::fits($exit, $hull->needsHole),
            'gates' => $byGates,
            'jump' => $hull === null || $at === $exit['id'] ? null : $this->jump($wayIn, $hull, $character, $at, $exit['id'], $pilotJumpSkills, $pilotJumpFatigue),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function jump(WayIn $wayIn, JumpHull $hull, Character $character, int $at, int $exitId, PilotJumpSkills $pilotJumpSkills, PilotJumpFatigue $pilotJumpFatigue): array
    {
        $systems = $this->systems;
        $levels = $pilotJumpSkills->levels($character);
        $jdc = $levels['jdc'] ?? self::ASSUMED_JDC;
        $range = $hull->range($jdc);
        $fuel = fn (float $ly): ?int => $levels === null ? null : $hull->fuel($ly, $levels['fuel'] ?? 0);
        $base = [
            'hull' => $hull->label,
            'cyno' => $hull->cyno,
            'jdc' => $jdc,
            'assumed' => $levels === null,
            'range_ly' => $range,
            'fatigue_ends' => $pilotJumpFatigue->of($character)['ends'] ?? null,
            'landing' => null, 'lighters' => [], 'now' => null, 'safest' => null, 'fastest' => null, 'meet' => null, 'hops' => null,
        ];

        // A highsec exit can't take a cyno: hulls that may enter highsec land next to it and gate in.
        $landing = JumpPlanner::canLightCyno($systems[$exitId]) ? ['id' => $exitId, 'name' => $systems[$exitId]['name'], 'gates' => 0] : ($hull->highsec ? JumpPlanner::landing($exitId) : null);
        if ($landing === null) {
            return $base;
        }
        $base['landing'] = [...$this->system($landing['id']), 'gates' => $landing['gates']];
        $base['lighters'] = $this->lighters($wayIn, $character, $landing['id']);
        $starts = $wayIn->inRange($landing['id'], $range, $hull->highsec);
        $withJump = function (?array $way) use ($starts, $fuel): ?array {
            if ($way === null) {
                return null;
            }
            $ly = $starts[$way['to']['id']];

            return [...$way, 'ly' => round($ly, 2), 'fuel' => $fuel($ly)];
        };

        if (isset($starts[$at])) {
            return [...$base, 'now' => ['ly' => round($starts[$at], 2), 'fuel' => $fuel($starts[$at])]];
        }
        $ways = $this->ways($wayIn, array_map(fn (): int => 0, $starts), $at, $hull->highsec);
        $base['safest'] = $withJump($ways['safest']);
        $base['fastest'] = $withJump($ways['fastest']);

        $meet = $wayIn->meetHalfway($at, $landing['id'], $range, $hull->highsec, $ways['safest']['gates'] ?? PHP_INT_MAX, $hull->highsec ? ($ways['safest']['low'] ?? 0) : PHP_INT_MAX);
        if ($meet !== null) {
            $base['meet'] = [
                ...$this->way($wayIn, ['to' => $meet['start'], 'gates' => $meet['gates'], 'low' => $meet['low'], 'path' => $meet['path']]),
                'cyno' => $this->system($meet['cyno']),
                'cyno_gates' => $meet['cyno_gates'],
                'first_ly' => round($meet['first_ly'], 2),
                'second_ly' => round($meet['second_ly'], 2),
                'fuel' => $levels === null || $hull->fuelPerLy === null ? null : (int) $fuel($meet['first_ly']) + (int) $fuel($meet['second_ly']),
            ];
        }
        $hops = $wayIn->hops($at, $landing['id'], $range);
        if ($hops !== null) {
            $base['hops'] = [
                'stops' => array_map(fn (int $id, float $ly): array => [...$this->system($id), 'ly' => round($ly, 2)], $hops['stops'], $hops['ly']),
                'fuel' => $levels === null || $hull->fuelPerLy === null ? null : (int) array_sum(array_map($fuel, $hops['ly'])),
            ];
        }

        return $base;
    }

    /**
     * 31 Dec: your other pilots online in k-space, by gates to where the cyno goes. The ones you
     * keep safe come last.
     *
     * @return list<array{character_id: int, name: string, ship: string|null, ship_type_id: int|null, system: array{id: int, name: string, security: float}, gates: int, low: int, keep_safe: bool}>
     */
    private function lighters(WayIn $wayIn, Character $jumping, int $landingId): array
    {
        $field = $wayIn->toNearest([$landingId => 0], true, false);
        $lighters = [];
        foreach ($this->others as $character) {
            $status = $character->characterStatus;
            $leg = $character->id === $jumping->id || ! $status?->is_online ? null : $wayIn->leg($field, (int) $status->solarsystem_id);
            if ($leg === null) {
                continue;
            }
            $lighters[] = [
                'character_id' => $character->id,
                'name' => (string) $character->name,
                'ship' => $status?->shipType?->name,
                'ship_type_id' => $status?->shipType?->id,
                'system' => $this->system((int) $status?->solarsystem_id),
                'gates' => $leg['gates'],
                'low' => $leg['low'],
                'keep_safe' => $character->keep_safe,
            ];
        }
        usort($lighters, fn (array $a, array $b): int => [$a['keep_safe'], $a['gates'], $a['name']] <=> [$b['keep_safe'], $b['gates'], $b['name']]);

        return array_slice($lighters, 0, self::MAX_LIGHTERS);
    }

    /**
     * @param  array<int, int>  $targets
     * @return array{safest: array<string, mixed>|null, fastest: array<string, mixed>|null}
     */
    private function ways(WayIn $wayIn, array $targets, int $from, bool $highsec): array
    {
        $safest = $wayIn->leg($wayIn->toNearest($targets, $highsec, true), $from);
        $fastest = $wayIn->leg($wayIn->toNearest($targets, $highsec, false), $from);

        return [
            'safest' => $safest === null ? null : $this->way($wayIn, $safest),
            'fastest' => $fastest === null || $safest === null || $fastest['gates'] >= $safest['gates'] ? null : $this->way($wayIn, $fastest),
        ];
    }

    /**
     * @param  TLeg  $leg
     * @return array<string, mixed>
     */
    private function way(WayIn $wayIn, array $leg): array
    {
        $kills = $this->kills ??= SystemKills::lastHour();
        $risky = [];
        foreach (array_slice($leg['path'], 1) as $id) {
            if (isset($kills[$id])) {
                $risky[] = [...$this->system($id), 'kills' => $kills[$id]];
            }
        }

        return [...$this->short($leg), 'waypoints' => $wayIn->waypoints($leg['path']), 'kills' => $risky];
    }

    /**
     * @param  TLeg  $leg
     * @return array{to: array{id: int, name: string, security: float}, gates: int, low: int}
     */
    private function short(array $leg): array
    {
        return ['to' => $this->system($leg['to']), 'gates' => $leg['gates'], 'low' => $leg['low']];
    }

    /**
     * @param  array{safest: array{cost: array<int, int>, next: array<int, int>, end: array<int, int>}, fastest: array{cost: array<int, int>, next: array<int, int>, end: array<int, int>}}  $fields
     * @param  array<int, array{id: int, map_solarsystem_id: int, alias: string|null, linked: bool, sure: int, maybe: int}>  $exits
     * @return array<string, mixed>|null
     */
    private function nearestByGates(WayIn $wayIn, array $fields, int $at, array $exits): ?array
    {
        $safest = $wayIn->leg($fields['safest'], $at);
        $fastest = $wayIn->leg($fields['fastest'], $at);
        if ($safest === null || $fastest === null) {
            return null;
        }

        return [
            'safest' => ['exit' => $this->exit($exits[$safest['to']]), 'gates' => $safest['gates'], 'low' => $safest['low']],
            'fastest' => ['exit' => $this->exit($exits[$fastest['to']]), 'gates' => $fastest['gates'], 'low' => $fastest['low']],
        ];
    }

    /**
     * Where a hull can jump to any exit it fits from, each with the closest such exit.
     *
     * @param  array<int, array{id: int, map_solarsystem_id: int, alias: string|null, linked: bool, sure: int, maybe: int}>  $exits
     * @return array{field: array{cost: array<int, int>, next: array<int, int>, end: array<int, int>}, exits: array<int, array{int, float}>}
     */
    private function jumpField(WayIn $wayIn, JumpHull $hull, float $range, array $exits): array
    {
        $nearest = [];
        foreach ($exits as $exit) {
            if (ChainExits::fits($exit, $hull->needsHole) === 'no') {
                continue;
            }
            foreach ($wayIn->inRange($exit['id'], $range, $hull->highsec) as $id => $ly) {
                if (! isset($nearest[$id]) || $ly < $nearest[$id][1]) {
                    $nearest[$id] = [$exit['id'], $ly];
                }
            }
        }

        return ['field' => $wayIn->toNearest(array_map(fn (): int => 0, $nearest), $hull->highsec, true), 'exits' => $nearest];
    }

    /**
     * @param  array{id: int, map_solarsystem_id: int, alias: string|null}  $exit
     * @return array{id: int, name: string, security: float, map_solarsystem_id: int, alias: string|null}
     */
    private function exit(array $exit): array
    {
        return [...$this->system($exit['id']), 'map_solarsystem_id' => $exit['map_solarsystem_id'], 'alias' => $exit['alias']];
    }

    /**
     * @return array{id: int, name: string, security: float}
     */
    private function system(int $id): array
    {
        $system = $this->systems[$id];

        return ['id' => $id, 'name' => $system['name'], 'security' => round($system['security'], 1)];
    }

    /**
     * @return Collection<int, Character>
     */
    private function pilots(User $user): Collection
    {
        return $user->characters()->with('characterStatus.shipType')->orderBy('name')->get();
    }

    private function no(string $reason): JsonResponse
    {
        return response()->json(['ok' => false, 'reason' => $reason]);
    }
}
