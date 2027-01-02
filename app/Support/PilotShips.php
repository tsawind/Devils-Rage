<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Killmail;
use App\Models\PilotShip;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * 31 Dec: keeps `pilot_ships` up to date: every pilot on a kill, and the ship it was in.
 */
final class PilotShips
{
    /** Capsules say nothing about what somebody flies. */
    private const array CAPSULES = [670, 33328];

    private const int ROWS_PER_QUERY = 500;

    public static function count(Killmail $killmail): void
    {
        self::store(self::rows([$killmail]));
    }

    /**
     * @param  iterable<Killmail>  $killmails
     */
    public static function countAll(iterable $killmails): void
    {
        self::store(self::rows($killmails));
    }

    /**
     * @param  iterable<Killmail>  $killmails
     * @return list<array{character_id: int, ship_type_id: int, kills: int, losses: int, last_solarsystem_id: int, last_at: string}>
     */
    private static function rows(iterable $killmails): array
    {
        $rows = [];
        foreach ($killmails as $killmail) {
            /** @var array<string, mixed> $data */
            $data = json_decode((string) json_encode($killmail->data), true) ?: [];
            $at = ($killmail->time instanceof DateTimeInterface ? CarbonImmutable::instance($killmail->time) : CarbonImmutable::parse((string) $killmail->time))->utc()->format('Y-m-d H:i:s');
            $seen = [];
            foreach ((array) ($data['attackers'] ?? []) as $attacker) {
                $seen[] = [(array) $attacker, 'kills'];
            }
            $seen[] = [(array) ($data['victim'] ?? []), 'losses'];
            foreach ($seen as [$who, $column]) {
                $character = (int) ($who['character_id'] ?? 0);
                $ship = (int) ($who['ship_type_id'] ?? 0);
                if ($character <= 0 || $ship <= 0 || in_array($ship, self::CAPSULES, true)) {
                    continue;
                }
                $key = $character.':'.$ship;
                $rows[$key] ??= ['character_id' => $character, 'ship_type_id' => $ship, 'kills' => 0, 'losses' => 0, 'last_solarsystem_id' => $killmail->solarsystem_id, 'last_at' => $at];
                $rows[$key][$column]++;
                if ($at > $rows[$key]['last_at']) {
                    $rows[$key]['last_at'] = $at;
                    $rows[$key]['last_solarsystem_id'] = $killmail->solarsystem_id;
                }
            }
        }

        return array_values($rows);
    }

    /**
     * @param  list<array{character_id: int, ship_type_id: int, kills: int, losses: int, last_solarsystem_id: int, last_at: string}>  $rows
     */
    private static function store(array $rows): void
    {
        foreach (array_chunk($rows, self::ROWS_PER_QUERY) as $chunk) {
            // The system before the time: MySQL sets them left to right, and compares the old time.
            $new = fn (string $column): string => DB::getDriverName() === 'sqlite' ? "excluded.{$column}" : "values({$column})";
            PilotShip::query()->upsert($chunk, ['character_id', 'ship_type_id'], [
                'kills' => DB::raw("pilot_ships.kills + {$new('kills')}"),
                'losses' => DB::raw("pilot_ships.losses + {$new('losses')}"),
                'last_solarsystem_id' => DB::raw("case when {$new('last_at')} >= pilot_ships.last_at then {$new('last_solarsystem_id')} else pilot_ships.last_solarsystem_id end"),
                'last_at' => DB::raw("case when {$new('last_at')} >= pilot_ships.last_at then {$new('last_at')} else pilot_ships.last_at end"),
            ]);
        }
    }
}
