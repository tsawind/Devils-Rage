<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * 30 Dec: ship kills per system in EVE's latest hourly numbers (public ESI, k-space only).
 */
final class SystemKills
{
    /**
     * @return array<int, int> system id → ships killed; empty when ESI can't be read
     */
    public static function lastHour(): array
    {
        /** @var array<int, int> */
        return Cache::remember('system-kills:last-hour', now()->addMinutes(15), function (): array {
            try {
                $response = Http::timeout(5)->get('https://esi.evetech.net/latest/universe/system_kills/');
            } catch (Throwable) {
                return [];
            }
            /** @var list<array{system_id: int, ship_kills: int}>|null $rows */
            $rows = $response->successful() ? $response->json() : null;

            return collect($rows ?? [])->where('ship_kills', '>', 0)->pluck('ship_kills', 'system_id')->all();
        });
    }
}
