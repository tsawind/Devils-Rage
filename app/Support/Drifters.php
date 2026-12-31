<?php

declare(strict_types=1);

namespace App\Support;

use App\Actions\MapSolarsystem\UpdateMapSolarsystemAction;
use App\Models\MapSolarsystem;
use Carbon\CarbonInterface;

/**
 * 31 Dec (Tsa: "A62 has 3 drifters in it … it's really a temporary thing"): drifters on a D-scan
 * show on the system for a while. A later scan without them only says so: a D-scan reaches
 * 14.3 AU, and may be narrow or filtered.
 */
final class Drifters
{
    public const int SHOW_HOURS = 12;

    public static function fromDscan(MapSolarsystem $system, string $body): void
    {
        $count = self::count($body);
        if ($count === 0 && ($system->drifters === null || $system->drifters_missed_at !== null)) {
            return;
        }
        app(UpdateMapSolarsystemAction::class)->handle($system, $count > 0 ? self::seen($count) : ['drifters_missed_at' => now()]);
    }

    /**
     * @return array{drifters: int|null, drifters_at: CarbonInterface|null, drifters_missed_at: null}
     */
    public static function seen(int $count): array
    {
        return ['drifters' => $count > 0 ? min($count, 50) : null, 'drifters_at' => $count > 0 ? now() : null, 'drifters_missed_at' => null];
    }

    public static function count(string $body): int
    {
        $drifters = 0;
        foreach (preg_split('~\R~', $body) ?: [] as $line) {
            $columns = array_map(trim(...), explode("\t", $line));
            if (count($columns) >= 4 && ctype_digit($columns[0])) {
                array_shift($columns);
            }
            if (count($columns) >= 3 && preg_match('~^Drifter (?:.* )?(?:Battleship|Battlecruiser|Cruiser|Dreadnought|Carrier)$~', $columns[1]) === 1) {
                $drifters++;
            }
        }

        return $drifters;
    }

    /**
     * @return array{count: int, at: string, missed_at: string|null}|null
     */
    public static function shown(MapSolarsystem $system): ?array
    {
        if (! $system->drifters || $system->drifters_at === null || $system->drifters_at->lt(now()->subHours(self::SHOW_HOURS))) {
            return null;
        }

        return ['count' => $system->drifters, 'at' => $system->drifters_at->toIso8601String(), 'missed_at' => $system->drifters_missed_at?->toIso8601String()];
    }
}
