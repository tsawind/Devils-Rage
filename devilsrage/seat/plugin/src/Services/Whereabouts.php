<?php

declare(strict_types=1);

namespace DevilsRage\Seat\Services;

use Illuminate\Support\Facades\DB;

/**
 * 30 Nov: docked or in space, and in which system, from SeAT's last ESI location of each
 * character (it needs the location scope; SeAT refreshes it on its own schedule).
 */
final class Whereabouts
{
    /**
     * @param  list<int>  $characterIds
     * @return array<int, array{docked: bool, system: string, at: ?string}>
     */
    public function of(array $characterIds): array
    {
        if ($characterIds === []) {
            return [];
        }
        $rows = DB::table('character_locations')->whereIn('character_id', $characterIds)->get(['character_id', 'solar_system_id', 'station_id', 'structure_id', 'updated_at']);
        $systems = DB::table('mapDenormalize')->whereIn('itemID', $rows->pluck('solar_system_id')->unique()->all())->pluck('itemName', 'itemID');
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->character_id] = [
                'docked' => ! empty($row->station_id) || ! empty($row->structure_id),
                'system' => (string) ($systems[$row->solar_system_id] ?? '?'),
                'at' => $row->updated_at,
            ];
        }

        return $out;
    }
}
