<?php

declare(strict_types=1);

namespace App\Support;

use SplPriorityQueue;

/**
 * 30 Dec: how a pilot in k-space gets to an exit of the chain: by gates, or by gates to a
 * system in jump range of it. Systems and gates are JumpPlanner's.
 *
 * Every way comes as "safest" (fewest lowsec / nullsec systems entered) and "fastest" (fewest
 * gates). Capitals (`$highsec` false) never go through highsec.
 *
 * @phpstan-type TSystem array{id: int, name: string, security: float, region_id: int, x: float, y: float, z: float}
 * @phpstan-type TLeg array{to: int, gates: int, low: int, path: list<int>}
 */
final readonly class WayIn
{
    private const int WEIGHT = 10_000;

    private const int FAR = PHP_INT_MAX;

    /** Zarzakh's gates lock you to the one you came in by. */
    private const int ZARZAKH_ID = 30_100_000;

    /** A cyno pilot moves at most this many gates from the exit, the jumping pilot at most this many. */
    private const int CYNO_GATES = 10;

    private const int PILOT_GATES = 12;

    private const int MAX_HOPS = 12;

    /** A waypoint list EVE takes in one go. */
    private const int MAX_WAYPOINTS = 20;

    /**
     * @param  array<int, TSystem>  $systems
     * @param  array<int, list<int>>  $gates
     */
    public function __construct(private array $systems, private array $gates) {}

    /**
     * The way from every system to the nearest of `$targets`.
     *
     * @param  array<int, int>  $targets  target system id → gates still to go after it (0 for the exit itself)
     * @return array{cost: array<int, int>, next: array<int, int>, end: array<int, int>}
     */
    public function toNearest(array $targets, bool $highsec, bool $safest): array
    {
        return $this->spread($targets, $highsec, $safest, true);
    }

    /**
     * @param  array{cost: array<int, int>, next: array<int, int>, end: array<int, int>}  $field
     * @return TLeg|null
     */
    public function leg(array $field, int $from): ?array
    {
        if (! isset($field['cost'][$from])) {
            return null;
        }
        $path = [$from];
        $at = $from;
        while (isset($field['next'][$at])) {
            $at = $field['next'][$at];
            $path[] = $at;
        }

        return ['to' => $at, 'gates' => count($path) - 1, 'low' => $this->lowOn($path), 'path' => $path];
    }

    /**
     * Everything in jump range of a system where a cyno can be lit, for a hull that can be there.
     *
     * @return array<int, float> system id → light years
     */
    public function inRange(int $landingId, float $range, bool $highsec): array
    {
        $landing = $this->systems[$landingId] ?? null;
        if ($landing === null || ! JumpPlanner::canLightCyno($landing)) {
            return [];
        }
        $found = [];
        foreach ($this->systems as $id => $system) {
            if ($id === $landingId || $id >= 31_000_000 || $id === self::ZARZAKH_ID || (! $highsec && JumpPlanner::isHighsec($system['security']))) {
                continue;
            }
            $ly = JumpPlanner::lightyears($system, $landing);
            if ($ly <= $range) {
                $found[$id] = $ly;
            }
        }

        return $found;
    }

    /**
     * The cyno pilot meets the jumping pilot part of the way: jump to the cyno, then once more
     * from there to the landing. Null when nothing beats `$insteadOf` gates.
     *
     * @return array{start: int, gates: int, low: int, path: list<int>, cyno: int, cyno_gates: int, first_ly: float, second_ly: float}|null
     */
    public function meetHalfway(int $from, int $landingId, float $range, bool $highsec, int $insteadOf, int $maxLow): ?array
    {
        $reach = $this->spread([$from => 0], $highsec, true, false);
        $cynoWalk = $this->spread([$landingId => 0], true, false, false);

        $cynos = [];
        foreach ($cynoWalk['cost'] as $id => $cost) {
            $walk = intdiv($cost, self::WEIGHT);
            if ($walk < 1 || $walk > self::CYNO_GATES || ! JumpPlanner::canLightCyno($this->systems[$id])) {
                continue;
            }
            $ly = JumpPlanner::lightyears($this->systems[$id], $this->systems[$landingId]);
            if ($ly <= $range) {
                $cynos[$id] = [$walk, $ly];
            }
        }

        $best = null;
        $bestScore = null;
        foreach ($reach['cost'] as $id => $cost) {
            $gates = $cost % self::WEIGHT;
            if ($gates > self::PILOT_GATES || $gates >= $insteadOf || intdiv($cost, self::WEIGHT) > $maxLow) {
                continue;
            }
            foreach ($cynos as $cynoId => [$walk, $second]) {
                if ($cynoId === $id) {
                    continue;
                }
                $first = JumpPlanner::lightyears($this->systems[$id], $this->systems[$cynoId]);
                $score = [$gates + $walk, $walk, $first + $second];
                if ($first <= $range && ($bestScore === null || $score < $bestScore)) {
                    $bestScore = $score;
                    $best = [$id, $cynoId, $walk, $first, $second];
                }
            }
        }
        if ($best === null) {
            return null;
        }
        $path = [$best[0]];
        while (isset($reach['next'][$path[0]])) {
            array_unshift($path, $reach['next'][$path[0]]);
        }

        return [
            'start' => $best[0], 'gates' => count($path) - 1, 'low' => $this->lowOn($path), 'path' => $path,
            'cyno' => $best[1], 'cyno_gates' => $best[2], 'first_ly' => $best[3], 'second_ly' => $best[4],
        ];
    }

    /**
     * Jumps only, cyno to cyno, without a gate: through lowsec when that works, else nullsec too.
     *
     * @return array{stops: list<int>, ly: list<float>}|null stops: every landing in order, the last is the target
     */
    public function hops(int $from, int $landingId, float $range): ?array
    {
        return $this->hopsThrough($from, $landingId, $range, false) ?? $this->hopsThrough($from, $landingId, $range, true);
    }

    /**
     * In-game waypoints that keep autopilot on this very path, whatever its route setting: a new
     * one wherever an equally short or shorter way would leave it.
     *
     * @param  list<int>  $path
     * @return list<int>
     */
    public function waypoints(array $path): array
    {
        $end = count($path) - 1;
        if ($end < 1) {
            return [];
        }
        $points = [];
        $at = 0;
        while ($at < $end) {
            $walk = $this->shortestFrom($path[$at], $end - $at);
            $to = $at + 1;
            $low = 0;
            for ($index = $at + 1; $index <= $end; $index++) {
                $low += JumpPlanner::isHighsec($this->systems[$path[$index]]['security']) ? 0 : 1;
                [$gates, $worst] = $walk[$path[$index]] ?? [0, 0];
                if ($gates !== $index - $at || $worst > $low) {
                    break;
                }
                $to = $index;
            }
            $points[] = $path[$to];
            $at = $to;
        }

        return count($points) > self::MAX_WAYPOINTS ? [$path[$end]] : $points;
    }

    /** @param  list<int>  $path */
    public function lowOn(array $path): int
    {
        return count(array_filter(array_slice($path, 1), fn (int $id): bool => ! JumpPlanner::isHighsec($this->systems[$id]['security'])));
    }

    /**
     * Dijkstra over the gates from `$starts`. `$inbound`: the ways go TO the starts (a pilot
     * travelling in), so the systems entered are counted from the pilot's side.
     *
     * @param  array<int, int>  $starts  system id → gates to add
     * @return array{cost: array<int, int>, next: array<int, int>, end: array<int, int>}
     */
    private function spread(array $starts, bool $highsec, bool $safest, bool $inbound): array
    {
        $cost = [];
        $next = [];
        $end = [];
        $done = [];
        /** @var SplPriorityQueue<int, int> $queue */
        $queue = new SplPriorityQueue;
        $queue->setExtractFlags(SplPriorityQueue::EXTR_DATA);
        foreach ($starts as $id => $extra) {
            if (! isset($this->systems[$id]) || (! $highsec && JumpPlanner::isHighsec($this->systems[$id]['security']))) {
                continue;
            }
            $cost[$id] = $extra * ($safest ? 1 : self::WEIGHT);
            $end[$id] = $id;
            $queue->insert($id, -$cost[$id]);
        }
        while (! $queue->isEmpty()) {
            $id = $queue->extract();
            if (isset($done[$id])) {
                continue;
            }
            $done[$id] = true;
            foreach ($this->gates[$id] ?? [] as $neighbour) {
                if (isset($done[$neighbour]) || $neighbour === self::ZARZAKH_ID || ! isset($this->systems[$neighbour])) {
                    continue;
                }
                if (! $highsec && JumpPlanner::isHighsec($this->systems[$neighbour]['security'])) {
                    continue;
                }
                $entered = $inbound ? $id : $neighbour;
                $low = JumpPlanner::isHighsec($this->systems[$entered]['security']) ? 0 : 1;
                $total = $cost[$id] + ($safest ? $low * self::WEIGHT + 1 : self::WEIGHT + $low);
                if ($total < ($cost[$neighbour] ?? self::FAR)) {
                    $cost[$neighbour] = $total;
                    $next[$neighbour] = $id;
                    $end[$neighbour] = $end[$id];
                    $queue->insert($neighbour, -$total);
                }
            }
        }

        return ['cost' => $cost, 'next' => $next, 'end' => $end];
    }

    /**
     * Gates and the most lowsec systems any of the shortest ways goes through.
     *
     * @return array<int, array{int, int}>
     */
    private function shortestFrom(int $from, int $limit): array
    {
        $found = [$from => [0, 0]];
        $layer = [$from];
        for ($gates = 1; $gates <= $limit && $layer !== []; $gates++) {
            $following = [];
            foreach ($layer as $id) {
                foreach ($this->gates[$id] ?? [] as $neighbour) {
                    if (! isset($this->systems[$neighbour])) {
                        continue;
                    }
                    $low = $found[$id][1] + (JumpPlanner::isHighsec($this->systems[$neighbour]['security']) ? 0 : 1);
                    if (! isset($found[$neighbour])) {
                        $found[$neighbour] = [$gates, $low];
                        $following[] = $neighbour;
                    } elseif ($found[$neighbour][0] === $gates && $low > $found[$neighbour][1]) {
                        $found[$neighbour][1] = $low;
                    }
                }
            }
            $layer = $following;
        }

        return $found;
    }

    /**
     * @return array{stops: list<int>, ly: list<float>}|null
     */
    private function hopsThrough(int $from, int $landingId, float $range, bool $nullsec): ?array
    {
        if (! isset($this->systems[$from], $this->systems[$landingId]) || $from === $landingId || ! JumpPlanner::canLightCyno($this->systems[$landingId])) {
            return null;
        }
        $cell = $range * JumpPlanner::METERS_PER_LIGHTYEAR;
        $cellOf = fn (array $system): array => [(int) floor($system['x'] / $cell), (int) floor($system['y'] / $cell), (int) floor($system['z'] / $cell)];
        $grid = [];
        foreach ($this->systems as $id => $system) {
            if ($id !== $from && JumpPlanner::canLightCyno($system) && ($nullsec || $id === $landingId || round($system['security'], 1) > 0.0)) {
                $grid[implode(':', $cellOf($system))][$id] = true;
            }
        }

        $total = [$from => 0.0];
        $previous = [];
        $layer = [$from];
        for ($hop = 1; $hop <= self::MAX_HOPS && $layer !== []; $hop++) {
            $reached = [];
            foreach ($layer as $id) {
                [$x, $y, $z] = $cellOf($this->systems[$id]);
                for ($dx = -1; $dx <= 1; $dx++) {
                    for ($dy = -1; $dy <= 1; $dy++) {
                        for ($dz = -1; $dz <= 1; $dz++) {
                            foreach (array_keys($grid[($x + $dx).':'.($y + $dy).':'.($z + $dz)] ?? []) as $candidate) {
                                if (isset($total[$candidate])) {
                                    continue;
                                }
                                $ly = JumpPlanner::lightyears($this->systems[$id], $this->systems[$candidate]);
                                if ($ly <= $range && $total[$id] + $ly < ($reached[$candidate] ?? INF)) {
                                    $reached[$candidate] = $total[$id] + $ly;
                                    $previous[$candidate] = $id;
                                }
                            }
                        }
                    }
                }
            }
            $total += $reached;
            if (isset($reached[$landingId])) {
                $stops = [$landingId];
                while (($previous[$stops[0]] ?? $from) !== $from) {
                    array_unshift($stops, $previous[$stops[0]]);
                }
                $ly = [];
                $at = $from;
                foreach ($stops as $stop) {
                    $ly[] = JumpPlanner::lightyears($this->systems[$at], $this->systems[$stop]);
                    $at = $stop;
                }

                return ['stops' => $stops, 'ly' => $ly];
            }
            $layer = array_keys($reached);
        }

        return null;
    }
}
