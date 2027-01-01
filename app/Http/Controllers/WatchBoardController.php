<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Events\MapSolarsystems\IntelChangedEvent;
use App\Models\Character;
use App\Models\IntelEntry;
use App\Models\IntelGroupMember;
use App\Models\IntelStructure;
use App\Models\Map;
use App\Models\MapSolarsystem;
use App\Models\Solarsystem;
use App\Models\User;
use App\Support\DscanIntel;
use App\Support\VisitorTracker;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * 28 Dec: the map's watch board: structure timers still running, the latest D-scan of each
 * system, and the holes of the systems with a timer, so it's clear what nobody watches. The page
 * adds the cameras itself.
 */
final class WatchBoardController extends Controller
{
    /** A timer that ran out stays this long: the fight is on. */
    private const int KEEP_ENDED_HOURS = 3;

    private const int SCAN_HOURS = 12;

    public function show(Map $map): JsonResponse
    {
        // Members only: a shared or public map doesn't tell visitors when we'd be where.
        Gate::authorize('viewCharacters', $map);

        $systems = $map->mapSolarsystems()->with('solarsystem:id,name')->get()->keyBy('solarsystem_id');
        $timers = IntelStructure::query()
            ->where('map_id', $map->id)
            ->where('timer_at', '>', now()->subHours(self::KEEP_ENDED_HOURS))
            ->where('state', '!=', 'gone')
            ->orderBy('timer_at')
            ->limit(50)
            ->get();
        $elsewhere = Solarsystem::query()->whereKey($timers->pluck('solarsystem_id')->diff($systems->keys())->all())->pluck('name', 'id');

        $scans = IntelEntry::query()
            ->where('map_id', $map->id)
            ->where('kind', 'dscan')
            ->where('updated_at', '>', now()->subHours(self::SCAN_HOURS))
            ->whereIn('solarsystem_id', $systems->keys()->all())
            ->latest('id')
            ->limit(300)
            ->get(['id', 'solarsystem_id', 'data', 'author_name', 'created_at', 'updated_at'])
            ->unique('solarsystem_id');

        $pressing = $timers->pluck('solarsystem_id')->map(fn (int $id): ?int => $systems->get($id)?->id)->filter()->values()->all();

        return response()->json([
            'now' => now()->toIso8601String(),
            'timers' => $timers->map(fn (IntelStructure $structure): array => [
                'id' => $structure->id,
                'kind' => $structure->kind,
                'name' => $structure->name,
                'owner' => $structure->owner,
                'state' => $structure->state,
                'timer_at' => $structure->timer_at?->toIso8601String(),
                'map_solarsystem_id' => $systems->get($structure->solarsystem_id)?->id,
                'system' => $this->nameOf($systems->get($structure->solarsystem_id)) ?? (string) $elsewhere->get($structure->solarsystem_id, '?'),
            ])->values()->all(),
            'scans' => $scans->map(fn (IntelEntry $entry): array => [
                'id' => $entry->id,
                'map_solarsystem_id' => $systems->get($entry->solarsystem_id)?->id,
                'system' => $this->nameOf($systems->get($entry->solarsystem_id)) ?? '?',
                'by' => $entry->data['pilot'] ?? $entry->author_name,
                'at' => DscanIntel::checkedAt($entry)->toIso8601String(),
                'ships' => $entry->data['ships'] ?? null,
                'classes' => $entry->data['classes'] ?? [],
                'ship_types' => (object) ($entry->data['ship_types'] ?? []),
                'combat_probes' => $entry->data['combat_probes'] ?? 0,
                'core_probes' => $entry->data['core_probes'] ?? 0,
                'change' => $entry->data['change'] ?? null,
            ])->values()->all(),
            'doors' => $this->doors($map, $pressing),
            'visitors' => VisitorTracker::board($map),
            'strangers' => VisitorTracker::atHome($map),
        ]);
    }

    /**
     * Whose farm a corporation or alliance is: linked to a group, or (no group) unlinked.
     */
    public function linkGroup(Request $request, Map $map, #[CurrentUser] User $user): JsonResponse
    {
        Gate::authorize('update', $map);
        $validated = $request->validate([
            'member' => ['required', 'string', 'max:120'],
            'group' => ['nullable', 'string', 'max:80'],
        ]);
        $member = mb_trim((string) $validated['member']);
        $group = mb_trim((string) ($validated['group'] ?? ''));
        $links = IntelGroupMember::query()->where('map_id', $map->id)->where('member_name', $member);
        if ($group === '') {
            $links->delete();
        } else {
            $character = $user->active_character;
            IntelGroupMember::query()->updateOrCreate(
                ['map_id' => $map->id, 'member_name' => $member],
                ['group_name' => $group, 'created_by_name' => $character instanceof Character ? ($character->seat_main_name ?? $character->name) : $user->name],
            );
        }
        IntelChangedEvent::dispatch($map->id);

        return response()->json(['groups' => (object) IntelGroupMember::groupsFor($map->id)]);
    }

    /**
     * The holes of these systems, as the camera pins name them.
     *
     * @param  list<int>  $mapSolarsystemIds
     * @return list<array{pin: string, map_solarsystem_id: int, name: string}>
     */
    private function doors(Map $map, array $mapSolarsystemIds): array
    {
        if ($mapSolarsystemIds === []) {
            return [];
        }
        $places = MapCameraController::placesFor($map);
        $connectionNames = array_column($places['connections'], 'name', 'id');
        $holeNames = array_column($places['holes'], 'name', 'id');
        $doors = [];
        foreach ($map->mapConnections()->get(['id', 'from_map_solarsystem_id', 'to_map_solarsystem_id']) as $connection) {
            foreach (array_intersect([$connection->from_map_solarsystem_id, $connection->to_map_solarsystem_id], $mapSolarsystemIds) as $id) {
                $doors[] = ['pin' => 'c:'.$connection->id, 'map_solarsystem_id' => (int) $id, 'name' => (string) ($connectionNames[$connection->id] ?? '?')];
            }
        }
        foreach (\App\Models\Signature::query()->whereKey(array_keys($holeNames))->whereIn('map_solarsystem_id', $mapSolarsystemIds)->get(['id', 'map_solarsystem_id']) as $signature) {
            $doors[] = ['pin' => 'h:'.$signature->id, 'map_solarsystem_id' => (int) $signature->map_solarsystem_id, 'name' => (string) $holeNames[$signature->id]];
        }

        return $doors;
    }

    private function nameOf(?MapSolarsystem $system): ?string
    {
        return $system instanceof MapSolarsystem ? ($system->alias ?: $system->solarsystem->name) : null;
    }
}
