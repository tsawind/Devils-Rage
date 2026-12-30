<?php

declare(strict_types=1);

namespace DevilsRage\Seat\Services;

use Illuminate\Support\Facades\DB;

/**
 * 30 Dec: what one ship has fitted, for the mapper's Fleet window (its jump mass: Higgs, plates,
 * props). It used to page through all of a pilot's assets, 15 at a time (Tsawind has 46 pages).
 */
class ShipFit
{
    /**
     * That very ship, in that pilot's own assets, or null (just bought, or not read yet). Never
     * another ship's fit (Tsa: "only add a fit if you know the exact name and fit from that exact
     * pilot").
     *
     * @return array{found: string, name: string, modules: list<array{type_id: int, flag: string}>}|null
     */
    public function of(int $characterId, int $shipTypeId, ?int $itemId): ?array
    {
        $ship = $itemId === null ? null : DB::table('character_assets')->where('character_id', $characterId)
            ->where('item_id', $itemId)->where('type_id', $shipTypeId)->first(['item_id', 'name']);
        if ($ship === null) {
            return null;
        }
        $rows = DB::table('character_assets')->where('character_id', $characterId)->where('location_id', $itemId)->get(['type_id', 'location_flag']);

        return ['found' => 'ship', 'name' => (string) $ship->name, 'modules' => self::fitted($rows)];
    }

    /**
     * What sits in a slot (not cargo, drones or ammo bays).
     *
     * @param  iterable<object>  $rows
     * @return list<array{type_id: int, flag: string}>
     */
    public static function fitted(iterable $rows): array
    {
        $modules = [];
        foreach ($rows as $row) {
            if (preg_match('/^(LoSlot|MedSlot|HiSlot|RigSlot)\d+$/', (string) $row->location_flag) === 1) {
                $modules[] = ['type_id' => (int) $row->type_id, 'flag' => (string) $row->location_flag];
            }
        }

        return $modules;
    }
}
