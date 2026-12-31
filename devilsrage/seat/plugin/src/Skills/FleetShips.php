<?php

declare(strict_types=1);

namespace DevilsRage\Seat\Skills;

/**
 * 31 Dec: the plain sums behind the Fleet planner (no database, so they can be tested alone).
 */
final class FleetShips
{
    public const MAX_SHIPS = 60;

    public const MAX_LINES = 15;

    /**
     * What came from the form, tidied: the same fit twice becomes one line; a line with neither a
     * fit nor a hull goes.
     *
     * @param  array<int|string, mixed>  $fits
     * @param  array<int|string, mixed>  $counts
     * @param  array<int|string, mixed>  $hulls  the hull a line without a fit is waiting for
     * @return list<array{fit: int, hull: string|null, count: int}>
     */
    public static function read(array $fits, array $counts, array $hulls = []): array
    {
        $lines = [];
        $left = self::MAX_SHIPS;
        foreach (array_keys($fits + $hulls) as $index) {
            $fit = max(0, (int) ($fits[$index] ?? 0));
            $hull = $fit > 0 ? null : (trim((string) ($hulls[$index] ?? '')) ?: null);
            $count = min($left, max(0, (int) ($counts[$index] ?? 0)));
            if ($count === 0 || ($fit === 0 && $hull === null)) {
                continue;
            }
            $key = $fit > 0 ? 'f'.$fit : 'h'.$hull;
            if (isset($lines[$key])) {
                $lines[$key]['count'] += $count;
            } elseif (count($lines) < self::MAX_LINES) {
                $lines[$key] = ['fit' => $fit, 'hull' => $hull === null ? null : mb_substr($hull, 0, 60), 'count' => $count];
            } else {
                continue;
            }
            $left -= $count;
        }

        return array_values($lines);
    }

    /**
     * How many of each person's accounts can fly a fit now, how many within a week, and how many
     * never mind (one pilot per account, the one that needs least).
     *
     * @param  array<string, list<int>>  $accounts  account key => its characters
     * @param  array<string, string>  $owners  account key => whose it is
     * @param  array<int, int>  $seconds  character => training left
     * @return array<string, array{ready: int, soon: int, later: int}>
     */
    public static function byPerson(array $accounts, array $owners, array $seconds, int $soon): array
    {
        $out = [];
        foreach ($accounts as $key => $characters) {
            $best = null;
            foreach ($characters as $character) {
                if (isset($seconds[$character])) {
                    $best = min($best ?? PHP_INT_MAX, $seconds[$character]);
                }
            }
            $owner = $owners[$key] ?? '';
            $out[$owner] ??= ['ready' => 0, 'soon' => 0, 'later' => 0];
            if ($best !== null) {
                $out[$owner][$best === 0 ? 'ready' : ($best <= $soon ? 'soon' : 'later')]++;
            }
        }

        return $out;
    }

    /**
     * The skills that hold the most pilots of a fleet back, the most common first.
     *
     * @param  list<array<int, int>>  $missing  per pilot: skill => level
     * @return array<int, array{pilots: int, level: int}> skill => how many need it, and the highest level asked for
     */
    public static function common(array $missing, int $limit = 6): array
    {
        $skills = [];
        foreach ($missing as $pilot) {
            foreach ($pilot as $skill => $level) {
                $skills[$skill] ??= ['pilots' => 0, 'level' => 0];
                $skills[$skill]['pilots']++;
                $skills[$skill]['level'] = max($skills[$skill]['level'], $level);
            }
        }
        uasort($skills, fn (array $a, array $b): int => $b['pilots'] <=> $a['pilots']);

        return array_slice($skills, 0, $limit, true);
    }
}
