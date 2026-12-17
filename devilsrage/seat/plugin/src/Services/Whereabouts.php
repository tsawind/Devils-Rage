<?php

declare(strict_types=1);

namespace DevilsRage\Seat\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 30 Nov: docked or in space, and in which system, from SeAT's last ESI location of each
 * character (it needs the location scope; SeAT refreshes it on its own schedule).
 * 17 Dec (Tsa: a launch group put a character in an Archon in space, no warning): the ship it's
 * in too (SeAT's character_ships), so the warning can say "in an Archon".
 */
final class Whereabouts
{
    /**
     * @param  list<int>  $characterIds
     * @return array<int, array{docked: bool, system: string, at: ?string, ship: ?string}>
     */
    public function of(array $characterIds): array
    {
        if ($characterIds === []) {
            return [];
        }
        $rows = DB::table('character_locations')->whereIn('character_id', $characterIds)->get(['character_id', 'solar_system_id', 'station_id', 'structure_id', 'updated_at']);
        $systems = DB::table('mapDenormalize')->whereIn('itemID', $rows->pluck('solar_system_id')->unique()->all())->pluck('itemName', 'itemID');
        $ships = [];
        if (Schema::hasTable('character_ships')) {
            $shipRows = DB::table('character_ships')->whereIn('character_id', $characterIds)->get(['character_id', 'ship_type_id']);
            $typeNames = DB::table('invTypes')->whereIn('typeID', $shipRows->pluck('ship_type_id')->unique()->all())->pluck('typeName', 'typeID');
            foreach ($shipRows as $ship) {
                $ships[(int) $ship->character_id] = isset($typeNames[$ship->ship_type_id]) ? (string) $typeNames[$ship->ship_type_id] : null;
            }
        }
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->character_id] = [
                'docked' => ! empty($row->station_id) || ! empty($row->structure_id),
                'system' => (string) ($systems[$row->solar_system_id] ?? '?'),
                'at' => $row->updated_at,
                'ship' => $ships[(int) $row->character_id] ?? null,
            ];
        }

        return $out;
    }
}
