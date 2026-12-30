<?php

declare(strict_types=1);

namespace DevilsRage\Seat\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 18 Dec (Tsa: see where everything is, whether it's near the wormholes, and how to move it to and
 * from the trade hubs; Discord alerts per row): asks the mapper (shared bot key) for the jumps from
 * home through the chain, the nearest exit and trade hub of each asset system, and sets / clears
 * one system's Discord watch. Null when the mapper can't be asked.
 */
final class MapperRoutes
{
    /**
     * @param  list<int>  $characterIds  the member's characters (the mapper finds its user by them)
     * @param  list<int>  $systemIds
     * @return array<string, mixed>|null
     */
    public function routes(array $characterIds, string $home, array $systemIds): ?array
    {
        return $this->ask('get', '/seat-api/asset-routes', ['characters' => implode(',', $characterIds), 'home' => $home, 'systems' => implode(',', array_slice($systemIds, 0, 400))]);
    }

    /**
     * @param  list<int>  $characterIds
     * @return array<string, mixed>|null
     */
    public function watch(array $characterIds, string $home, int $systemId, bool $on, int $maxJumps): ?array
    {
        return $this->ask('post', '/seat-api/asset-watch', ['characters' => implode(',', $characterIds), 'home' => $home, 'system' => $systemId, 'on' => $on, 'max_jumps' => $maxJumps]);
    }

    /**
     * 29 Dec: sets the in-game destination (then the stops after it) of some of the member's own
     * characters; without systems it only says who is online and may.
     *
     * @param  list<int>  $characterIds  the member's characters
     * @param  list<int>  $pilotIds
     * @param  list<int>  $systemIds
     * @return array<string, mixed>|null
     */
    public function waypoint(array $characterIds, array $pilotIds, array $systemIds, bool $add): ?array
    {
        return $this->ask('post', '/seat-api/asset-waypoint', ['characters' => implode(',', $characterIds), 'pilots' => $pilotIds, 'systems' => $systemIds, 'add' => $add], 25);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function ask(string $method, string $path, array $data, int $timeout = 6): ?array
    {
        $key = (string) config('devilsrage.bot_api_key', '');
        $url = rtrim((string) config('devilsrage.mapper_url', ''), '/');
        if (strlen($key) < 32 || $url === '') {
            return null;
        }
        try {
            $request = Http::timeout($timeout)->acceptJson()->withHeaders(['X-DR-Key' => $key, 'User-Agent' => "Devil's Rage SeAT plugin"]);
            $response = $method === 'post' ? $request->asJson()->post($url.$path, $data) : $request->get($url.$path, $data);
            if ($response->status() === 422) {
                return ['error' => (string) $response->json('message', 'The mapper said no.')];
            }
            if (! $response->successful()) {
                Log::warning('devilsrage: the mapper answered '.$response->status().' for '.$path);

                return null;
            }

            return (array) $response->json();
        } catch (Throwable $e) {
            Log::warning('devilsrage: could not ask the mapper ('.$path.'): '.$e->getMessage());

            return null;
        }
    }
}
