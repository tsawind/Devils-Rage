<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\ConnectionType;
use App\Enums\ShipSize;
use App\Models\Map;
use App\Models\MapConnection;
use App\Models\MapSolarsystem;

/**
 * 30 Dec: the k-space systems on a map that link to its home system, and how big a ship gets
 * from there to home (the widest way through the holes).
 */
final class ChainExits
{
    private const array RANK = ['frigate' => 1, 'medium' => 2, 'large' => 3, 'xlarge' => 4];

    /**
     * @return array<int, array{id: int, map_solarsystem_id: int, alias: string|null, linked: bool, sure: int, maybe: int}>
     *                                                                                                                      solar system id → the exit; sure: the size every hole is known to take, maybe: the same with unknown sizes counted as big
     */
    public static function of(Map $map): array
    {
        $placed = MapSolarsystem::query()->where('map_id', $map->id)->get(['id', 'solarsystem_id', 'alias'])->keyBy('id');
        $links = [];
        MapConnection::query()->where('map_id', $map->id)->get()->each(function (MapConnection $connection) use (&$links): void {
            $size = $connection->ship_size instanceof ShipSize ? self::RANK[$connection->ship_size->value] : null;
            $gate = $connection->type === ConnectionType::Stargate;
            $ranks = $gate ? [4, 4] : [$size ?? 0, $size ?? 4];
            $links[$connection->from_map_solarsystem_id][] = [$connection->to_map_solarsystem_id, ...$ranks];
            $links[$connection->to_map_solarsystem_id][] = [$connection->from_map_solarsystem_id, ...$ranks];
        });
        $home = $placed->first(fn (MapSolarsystem $system): bool => $system->solarsystem_id === $map->home_solarsystem_id)?->id;
        $sure = self::widest($links, $home, 1);
        $maybe = self::widest($links, $home, 2);

        $exits = [];
        foreach ($placed as $system) {
            if ($system->solarsystem_id >= 31_000_000) {
                continue;
            }
            $exits[$system->solarsystem_id] = [
                'id' => $system->solarsystem_id,
                'map_solarsystem_id' => $system->id,
                'alias' => $system->alias,
                'linked' => $home === null || isset($maybe[$system->id]),
                'sure' => $sure[$system->id] ?? 0,
                'maybe' => $maybe[$system->id] ?? 0,
            ];
        }

        return $exits;
    }

    /**
     * Whether a ship fits all the way from this exit to home: yes, no, or a hole's size isn't known.
     *
     * @param  array{sure: int, maybe: int, linked: bool}  $exit
     */
    public static function fits(array $exit, string $needs): string
    {
        $rank = self::RANK[$needs];

        return match (true) {
            ! $exit['linked'] || $exit['maybe'] === 0 => 'unknown',
            $exit['sure'] >= $rank => 'yes',
            $exit['maybe'] >= $rank => 'unknown',
            default => 'no',
        };
    }

    /**
     * @param  array<int, list<array{int, int, int}>>  $links
     * @return array<int, int> map system id → the smallest hole on its widest way home
     */
    private static function widest(array $links, ?int $home, int $which): array
    {
        if ($home === null) {
            return [];
        }
        $width = [$home => 4];
        $queue = [$home];
        while ($queue !== []) {
            $at = array_shift($queue);
            foreach ($links[$at] ?? [] as $link) {
                $through = min($width[$at], $link[$which]);
                if ($through > ($width[$link[0]] ?? -1)) {
                    $width[$link[0]] = $through;
                    $queue[] = $link[0];
                }
            }
        }

        return $width;
    }
}
