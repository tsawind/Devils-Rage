<?php

declare(strict_types=1);

namespace App\Http\Controllers\Seat;

use App\Http\Controllers\Controller;
use App\Models\Character;
use App\Models\DiscordAssetWatch;
use App\Models\Map;
use App\Models\MapSolarsystem;
use App\Models\Solarsystem;
use App\Models\User;
use App\Services\Discord\ChainWayDescriber;
use App\Services\Routing\MapProximityPathfinder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;

/**
 * 18 Dec (Tsa: the Assets page should show where everything is, whether it's near the wormholes,
 * and how to move it to and from the trade hubs; Discord alerts added and removed per row).
 * Asked by SeAT only (the shared bot key in X-DR-Key), for one member named by their characters:
 *  - routes: for each of their asset systems, the jumps from home through the home map's chain,
 *    the nearest k-space exit on that map and its gate jumps, and the nearest trade hub;
 *  - their per-system Discord watches, set and cleared here.
 */
final class SeatAssetRoutesController extends Controller
{
    /** Trade hubs: solar system id => name. */
    public const array HUBS = [30000142 => 'Jita', 30002187 => 'Amarr', 30002659 => 'Dodixie', 30002510 => 'Rens', 30002053 => 'Hek'];

    private const int MAX_SYSTEMS = 400;

    private const int MAX_JUMPS = 60;

    public function __construct(private readonly MapProximityPathfinder $pathfinder, private readonly ChainWayDescriber $chain) {}

    public function routes(Request $request): JsonResponse
    {
        $this->authorizeSeat($request);
        [$user, $maps, $home] = $this->member($request);
        $systems = collect(explode(',', (string) $request->query('systems', '')))
            ->map(fn (string $id): int => (int) mb_trim($id))->filter(fn (int $id): bool => $id > 0)
            ->unique()->take(self::MAX_SYSTEMS)->values()->all();

        $fromHome = [];
        $exits = [];
        $aliases = [];
        if ($home !== null && $maps !== []) {
            $edges = [];
            foreach ($maps as $map) {
                array_push($edges, ...$map->wormholeEdges());
            }
            $fromHome = $this->pathfinder->withinJumps([$home->id], $edges, [], self::MAX_JUMPS);
            $exits = Solarsystem::query()
                ->whereIn('id', MapSolarsystem::query()->whereIn('map_id', array_map(fn (Map $m): int => $m->id, $maps))->pluck('solarsystem_id'))
                ->where('type', 'eve')->pluck('name', 'id')->all();
            $aliases = $this->aliases($maps, array_map(intval(...), array_keys($exits)));
        }
        // Gate jumps from each exit (the chain changes, so a short cache) and each hub (gates don't).
        $exitJumps = [];
        foreach ($exits as $exitId => $name) {
            $exitJumps[$exitId] = Cache::remember('seat-api:gate-jumps:'.$exitId, 600, fn (): array => $this->pathfinder->withinJumps([$exitId], [], [], 30));
        }
        $hubJumps = [];
        foreach (array_keys(self::HUBS) as $hubId) {
            $hubJumps[$hubId] = Cache::remember('seat-api:gate-jumps-hub:'.$hubId, 86400, fn (): array => $this->pathfinder->withinJumps([$hubId], [], [], self::MAX_JUMPS));
        }
        $known = Solarsystem::query()->whereIn('id', $systems)->get(['id', 'name', 'security', 'type'])->keyBy('id');

        $out = [];
        foreach ($systems as $systemId) {
            $system = $known->get($systemId);
            if ($system === null) {
                continue;
            }
            $exit = null;
            foreach ($exitJumps as $exitId => $reach) {
                if (isset($reach[$systemId]) && ($exit === null || $reach[$systemId] < $exit['jumps'])) {
                    $exit = ['id' => (int) $exitId, 'name' => (string) $exits[$exitId], 'alias' => $aliases[$exitId] ?? null, 'jumps' => (int) $reach[$systemId]];
                }
            }
            $hub = null;
            foreach ($hubJumps as $hubId => $reach) {
                if (isset($reach[$systemId]) && ($hub === null || $reach[$systemId] < $hub['jumps'])) {
                    $hub = ['name' => self::HUBS[$hubId], 'jumps' => (int) $reach[$systemId]];
                }
            }
            $out[(string) $systemId] = [
                'name' => (string) $system->name,
                'security' => round((float) $system->security, 1),
                'wormhole' => $system->type !== 'eve',
                'from_home' => isset($fromHome[$systemId]) ? (int) $fromHome[$systemId] : null,
                'exit' => $exit,
                'hub' => $hub,
            ];
        }

        return response()->json([
            'home' => $home?->name,
            'maps' => array_map(fn (Map $m): string => (string) $m->name, $maps),
            'exits' => array_values($exits),
            // 29 Dec (Tsa: "make the route more clear, i.e. Channace is B30"): with their map names.
            'exit_list' => array_map(fn (int $id): array => ['id' => $id, 'name' => (string) $exits[$id], 'alias' => $aliases[$id] ?? null, 'from_home' => $fromHome[$id] ?? null], array_map(intval(...), array_keys($exits))),
            'systems' => $out,
            'watches' => $this->watches($user, $maps),
            'discord' => $user?->discordAccount !== null,
        ]);
    }

    /**
     * What the map calls each of these systems ("B30", "Bravo"); left out when it has no name there.
     *
     * @param  list<Map>  $maps
     * @param  list<int>  $solarsystemIds
     * @return array<int, string>
     */
    private function aliases(array $maps, array $solarsystemIds): array
    {
        $names = [];
        $placed = MapSolarsystem::query()->whereIn('map_id', array_map(fn (Map $map): int => $map->id, $maps))->whereIn('solarsystem_id', $solarsystemIds)
            ->whereNotNull('alias')->where('alias', '!=', '')->with('solarsystem:id,name')->orderBy('map_id')->get();
        foreach ($placed as $system) {
            $names[(int) $system->solarsystem_id] ??= $this->chain->name($system);
        }

        return $names;
    }

    /** Set (on=1) or clear one system's Discord watch on the home map. */
    public function watch(Request $request): JsonResponse
    {
        $this->authorizeSeat($request);
        $data = $request->validate([
            'system' => ['required', 'integer', 'min:1'],
            'on' => ['required', 'boolean'],
            'max_jumps' => ['nullable', 'integer', 'min:0', 'max:20'],
        ]);
        [$user, $maps] = $this->member($request);
        if ($user === null || $maps === []) {
            return response()->json(['message' => 'The mapper doesn\'t know these characters, or they can\'t see the home map.'], 422);
        }
        if ($user->discordAccount === null) {
            return response()->json(['message' => 'Link Discord on the mapper first (the bot DMs the alert).'], 422);
        }
        $map = $maps[0];
        $where = ['user_id' => $user->id, 'map_id' => $map->id, 'solarsystem_id' => (int) $data['system']];
        if ($data['on']) {
            DiscordAssetWatch::query()->updateOrCreate($where, ['max_jumps' => (int) ($data['max_jumps'] ?? 5), 'ships_only' => false]);
        } else {
            DiscordAssetWatch::query()->where($where)->delete();
        }

        return response()->json(['watches' => $this->watches($user, $maps)]);
    }

    private function authorizeSeat(Request $request): void
    {
        $key = (string) config('services.seat_bot.key');
        abort_if(mb_strlen($key) < 32, 404);
        abort_unless(hash_equals($key, (string) $request->header('X-DR-Key', '')), 401);
    }

    /**
     * The member (the mapper user owning these characters), the home maps they can see (maps
     * with the home system on them) and the home system.
     *
     * @return array{0: User|null, 1: list<Map>, 2: Solarsystem|null}
     */
    private function member(Request $request): array
    {
        $ids = collect(explode(',', (string) $request->input('characters', '')))
            ->map(fn (string $id): int => (int) mb_trim($id))->filter(fn (int $id): bool => $id > 0)->take(300)->all();
        $userId = Character::query()->whereIn('id', $ids)->whereNotNull('user_id')->value('user_id');
        $user = $userId !== null ? User::query()->with('discordAccount')->find($userId) : null;
        $home = Solarsystem::query()->where('name', (string) $request->input('home', ''))->first();
        if ($user === null || $home === null) {
            return [$user, [], $home];
        }
        $maps = Map::query()->whereIn('id', MapSolarsystem::query()->where('solarsystem_id', $home->id)->pluck('map_id'))->orderBy('id')->get()
            ->filter(fn (Map $map): bool => Gate::forUser($user)->allows('view', $map))->values()->all();

        return [$user, $maps, $home];
    }

    /**
     * @param  list<Map>  $maps
     * @return list<array{system: int, max_jumps: int}>
     */
    private function watches(?User $user, array $maps): array
    {
        if ($user === null || $maps === []) {
            return [];
        }

        return DiscordAssetWatch::query()->where('user_id', $user->id)->whereIn('map_id', array_map(fn (Map $m): int => $m->id, $maps))
            ->whereNotNull('solarsystem_id')->get()
            ->map(fn (DiscordAssetWatch $w): array => ['system' => (int) $w->solarsystem_id, 'max_jumps' => (int) $w->max_jumps])->values()->all();
    }
}
