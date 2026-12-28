<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\IntelEntry;
use App\Models\Type;
use Carbon\CarbonImmutable;

/**
 * 28 Dec: what a D-scan means for whoever isn't looking at that client: how many ships, of which
 * classes, whether someone is probing, and what came and went since the last scan of the system.
 */
final class DscanIntel
{
    private const int SHIP_CATEGORY = 6;

    /** Older than this, a scan is no "last time" to compare with. */
    private const int COMPARE_MINUTES = 120;

    /**
     * @return array<string, mixed>
     */
    public static function describe(string $body, ?IntelEntry $previous = null, ?string $pilot = null): array
    {
        $summary = DscanSummary::parse($body);
        $counts = array_column($summary['types'], 'count', 'type');
        $types = Type::query()->whereIn('name', array_keys($counts))->with('group:id,name,category_id')->get(['id', 'name', 'group_id'])->keyBy('name');

        $ships = [];
        $classes = [];
        foreach ($counts as $name => $count) {
            $group = $types->get($name)?->group;
            if ($group === null || (int) $group->category_id !== self::SHIP_CATEGORY) {
                continue;
            }
            $ships[$name] = $count;
            $classes[$group->name] = ($classes[$group->name] ?? 0) + $count;
        }
        arsort($classes);

        return [
            ...$summary,
            'pilot' => $pilot,
            'ships' => array_sum($ships),
            'ship_types' => $ships,
            'classes' => array_map(fn (string $name, int $count): array => ['name' => $name, 'count' => $count], array_keys($classes), array_values($classes)),
            'combat_probes' => self::probes($counts, 'combat'),
            'core_probes' => self::probes($counts, 'core'),
            'change' => self::change($ships, $previous),
        ];
    }

    /**
     * @param  array<string, int>  $counts
     */
    private static function probes(array $counts, string $which): int
    {
        return array_sum(array_filter($counts, fn (string $type): bool => str_contains(mb_strtolower($type), $which) && str_contains(mb_strtolower($type), 'scanner probe'), ARRAY_FILTER_USE_KEY));
    }

    /**
     * @param  array<string, int>  $ships
     * @return array{since: string, came: array<string, int>, went: array<string, int>}|null
     */
    private static function change(array $ships, ?IntelEntry $previous): ?array
    {
        $before = $previous?->data['ship_types'] ?? null;
        if (! $previous instanceof IntelEntry || ! is_array($before)) {
            return null;
        }
        $seen = self::checkedAt($previous);
        if ($seen->lt(CarbonImmutable::now()->subMinutes(self::COMPARE_MINUTES))) {
            return null;
        }
        $came = [];
        $went = [];
        foreach (array_unique([...array_keys($ships), ...array_keys($before)]) as $type) {
            $difference = ($ships[$type] ?? 0) - (int) ($before[$type] ?? 0);
            if ($difference > 0) {
                $came[$type] = $difference;
            } elseif ($difference < 0) {
                $went[$type] = -$difference;
            }
        }

        return ['since' => $seen->toIso8601String(), 'came' => $came, 'went' => $went];
    }

    /** When it was last taken: the same picture scanned again only moves this. */
    public static function checkedAt(IntelEntry $entry): CarbonImmutable
    {
        $again = $entry->data['checked_at'] ?? null;

        return is_string($again) ? CarbonImmutable::parse($again) : CarbonImmutable::instance($entry->created_at);
    }
}
