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
     * The ship itself, in the pilot's or the corporation's assets; not seen by SeAT yet (just
     * bought, or taken from a hangar since the last read): the pilot's other ships of that type,
     * when they all have the same fit.
     *
     * @return array{found: string, modules: list<array{type_id: int, flag: string}>}|null
     */
    public function of(int $characterId, int $shipTypeId, ?int $itemId): ?array
    {
        if ($itemId !== null) {
            foreach (['character_assets', 'corporation_assets'] as $table) {
                if (DB::table($table)->where('item_id', $itemId)->where('type_id', $shipTypeId)->exists()) {
                    return ['found' => 'ship', 'modules' => $this->modules($table, [$itemId])[$itemId] ?? []];
                }
            }
        }

        $others = DB::table('character_assets')->where('character_id', $characterId)->where('type_id', $shipTypeId)
            ->where('is_singleton', true)->pluck('item_id')->map(fn ($id): int => (int) $id)->all();
        $fitted = array_values($this->modules('character_assets', $others));
        $modules = self::sameFit($fitted);

        return $modules === null ? null : ['found' => 'same type', 'modules' => $modules];
    }

    /**
     * @param  list<int>  $itemIds
     * @return array<int, list<array{type_id: int, flag: string}>>
     */
    private function modules(string $table, array $itemIds): array
    {
        $out = [];
        $rows = $itemIds === [] ? [] : DB::table($table)->whereIn('location_id', $itemIds)->get(['location_id', 'type_id', 'location_flag']);
        foreach ($rows as $row) {
            if (preg_match('/^(LoSlot|MedSlot|HiSlot|RigSlot)\d+$/', (string) $row->location_flag) === 1) {
                $out[(int) $row->location_id][] = ['type_id' => (int) $row->type_id, 'flag' => (string) $row->location_flag];
            }
        }

        return $out;
    }

    /**
     * The one fit these ships share (whatever slot each module sits in), or null.
     *
     * @param  list<list<array{type_id: int, flag: string}>>  $fits
     * @return list<array{type_id: int, flag: string}>|null
     */
    public static function sameFit(array $fits): ?array
    {
        $kinds = [];
        foreach ($fits as $modules) {
            $types = array_column($modules, 'type_id');
            sort($types);
            $kinds[implode(',', $types)] = $modules;
        }

        return count($kinds) === 1 ? reset($kinds) : null;
    }
}
