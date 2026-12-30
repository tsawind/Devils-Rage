<?php

declare(strict_types=1);

namespace DevilsRage\Seat\Skills;

/**
 * 30 Dec (Tsa: "a secondary launch group of 1 Broadsword, 10 Vargurs, 1 Claymore, 1 Bifrost" and
 * "my other alts don't have the skills, ships, and implants yet"): who sits in which ship so the
 * whole fleet needs the fewest skill points more. One character per account at a time.
 */
final class FleetMatch
{
    /** A seat nobody can take costs this much, so real pilots always go first. */
    private const NOBODY = 1.0e15;

    /**
     * @param  list<string>  $seats  what each seat flies (fit keys, one per ship)
     * @param  array<string, list<int>>  $accounts  account key => its character ids
     * @param  array<string, array<int, float>>  $missing  fit key => character id => SP missing
     * @return list<array{seat: string, account: string|null, character_id: int|null, missing: float|null}>
     */
    public static function assign(array $seats, array $accounts, array $missing): array
    {
        $keys = array_map(strval(...), array_keys($accounts));
        // The best pilot of each account for each fit.
        $best = [];
        foreach (array_unique($seats) as $fit) {
            foreach ($keys as $account) {
                $pick = null;
                foreach ($accounts[$account] as $character) {
                    $points = $missing[$fit][$character] ?? null;
                    if ($points !== null && ($pick === null || $points < $pick[1])) {
                        $pick = [$character, (float) $points];
                    }
                }
                $best[$fit][$account] = $pick;
            }
        }

        $size = max(count($seats), count($keys));
        $cost = [];
        for ($row = 0; $row < $size; $row++) {
            for ($column = 0; $column < $size; $column++) {
                $pick = isset($seats[$row], $keys[$column]) ? $best[$seats[$row]][$keys[$column]] : null;
                $cost[$row][$column] = $pick !== null ? $pick[1] : (isset($seats[$row]) ? self::NOBODY : 0.0);
            }
        }

        $out = [];
        foreach (self::cheapest($cost) as $row => $column) {
            if (! isset($seats[$row])) {
                continue;
            }
            $account = $keys[$column] ?? null;
            $pick = $account === null ? null : $best[$seats[$row]][$account];
            $out[$row] = ['seat' => $seats[$row], 'account' => $pick === null ? null : $account, 'character_id' => $pick[0] ?? null, 'missing' => $pick[1] ?? null];
        }
        ksort($out);

        return array_values($out);
    }

    /**
     * The cheapest way to give every row its own column (Hungarian method, square matrix).
     *
     * @param  list<list<float>>  $cost
     * @return array<int, int> row => column
     */
    private static function cheapest(array $cost): array
    {
        $n = count($cost);
        $u = $v = array_fill(0, $n + 1, 0.0);
        $match = $way = array_fill(0, $n + 1, 0);
        for ($i = 1; $i <= $n; $i++) {
            $match[0] = $i;
            $j0 = 0;
            $low = array_fill(0, $n + 1, INF);
            $used = array_fill(0, $n + 1, false);
            do {
                $used[$j0] = true;
                $i0 = $match[$j0];
                $delta = INF;
                $j1 = 0;
                for ($j = 1; $j <= $n; $j++) {
                    if ($used[$j]) {
                        continue;
                    }
                    $now = $cost[$i0 - 1][$j - 1] - $u[$i0] - $v[$j];
                    if ($now < $low[$j]) {
                        $low[$j] = $now;
                        $way[$j] = $j0;
                    }
                    if ($low[$j] < $delta) {
                        $delta = $low[$j];
                        $j1 = $j;
                    }
                }
                for ($j = 0; $j <= $n; $j++) {
                    if ($used[$j]) {
                        $u[$match[$j]] += $delta;
                        $v[$j] -= $delta;
                    } else {
                        $low[$j] -= $delta;
                    }
                }
                $j0 = $j1;
            } while ($match[$j0] !== 0);
            do {
                $j1 = $way[$j0];
                $match[$j0] = $match[$j1];
                $j0 = $j1;
            } while ($j0 !== 0);
        }
        $rows = [];
        for ($j = 1; $j <= $n; $j++) {
            $rows[$match[$j] - 1] = $j - 1;
        }

        return $rows;
    }

    /**
     * How much of a fit a ship has on it, 0–100 (modules by type and number, cargo left out).
     *
     * @param  array<int, int>  $fit  type id => how many
     * @param  array<int, int>  $fitted  type id => how many
     */
    public static function fitted(array $fit, array $fitted): int
    {
        $want = array_sum($fit);
        if ($want === 0) {
            return 0;
        }
        $have = 0;
        foreach ($fit as $type => $count) {
            $have += min($count, $fitted[$type] ?? 0);
        }

        return (int) floor(100 * $have / $want);
    }
}
