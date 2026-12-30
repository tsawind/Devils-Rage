<?php

declare(strict_types=1);

namespace App\Http\Controllers\Seat;

use App\Actions\SetWaypointAction;
use App\Builders\EsiTokenBuilder;
use App\Http\Controllers\Controller;
use App\Models\Character;
use App\Models\Solarsystem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 29 Dec (Tsa: a "set desto" on the Assets page, for the one with the items and the clients
 * online, and back to the entrance): sets EVE's autopilot destination. Asked by SeAT only (the
 * shared bot key), for the characters of the member signed in there; only those the mapper knows
 * as one user's are ever touched. Without systems it just says who is online.
 */
final class SeatAssetWaypointController extends Controller
{
    public function store(Request $request, SetWaypointAction $setWaypoint): JsonResponse
    {
        $key = (string) config('services.seat_bot.key');
        abort_if(mb_strlen($key) < 32, 404);
        abort_unless(hash_equals($key, (string) $request->header('X-DR-Key', '')), 401);
        $data = $request->validate([
            'characters' => ['required', 'string'],
            'pilots' => ['nullable', 'array', 'max:50'],
            'pilots.*' => ['integer', 'min:1'],
            'systems' => ['nullable', 'array', 'max:5'],
            'systems.*' => ['integer', 'min:1'],
            'add' => ['nullable', 'boolean'],
        ]);

        $mine = $this->pilots((string) $data['characters']);
        $list = $mine->map(fn (Character $pilot): array => [
            'id' => $pilot->id,
            'name' => $pilot->name,
            'online' => (bool) $pilot->characterStatus?->is_online,
            'system' => $pilot->characterStatus?->solarsystem?->name,
            'allowed' => (bool) $pilot->getAttribute('may_set_waypoints'),
        ])->values()->all();
        $systems = array_map(intval(...), array_values($data['systems'] ?? []));
        if ($systems === []) {
            return response()->json(['pilots' => $list]);
        }

        $names = Solarsystem::query()->whereKey($systems)->pluck('name', 'id');
        if ($names->count() !== count(array_unique($systems))) {
            return response()->json(['message' => 'The mapper doesn\'t know that system.'], 422);
        }
        $wanted = array_map(intval(...), $data['pilots'] ?? []);
        $chosen = $mine->filter(fn (Character $pilot): bool => in_array($pilot->id, $wanted, true) && (bool) $pilot->characterStatus?->is_online && (bool) $pilot->getAttribute('may_set_waypoints'));
        if ($chosen->isEmpty()) {
            return response()->json(['message' => 'None of them is online with the waypoint permission.', 'pilots' => $list], 422);
        }

        $set = [];
        $failed = [];
        foreach ($chosen as $pilot) {
            $this->setFor($pilot, $systems, (bool) ($data['add'] ?? false), $setWaypoint) ? $set[] = $pilot->name : $failed[] = $pilot->name;
        }
        $way = implode(', then ', array_map(fn (int $id): string => (string) $names[$id], $systems));
        $message = $set === [] ? '' : sprintf('%s %s for %s.', $way, ($data['add'] ?? false) ? 'added' : 'set', implode(', ', $set));
        if ($failed !== []) {
            $message = mb_trim($message.' EVE didn\'t take it for '.implode(', ', $failed).'.');
        }

        return response()->json(['pilots' => $list, 'set' => $set, 'failed' => $failed, 'message' => $message]);
    }

    /**
     * @param  list<int>  $systems
     */
    private function setFor(Character $pilot, array $systems, bool $add, SetWaypointAction $setWaypoint): bool
    {
        try {
            foreach ($systems as $position => $system) {
                if (! $setWaypoint->handle($pilot, ['destination_id' => $system, 'clear_other_waypoints' => ! $add && $position === 0, 'add_to_beginning' => false])) {
                    return false;
                }
            }
        } catch (ConnectionException) {
            return false;
        }

        return true;
    }

    /**
     * The characters SeAT named that are one mapper user's.
     *
     * @return Collection<int, Character>
     */
    private function pilots(string $characters): Collection
    {
        $ids = collect(explode(',', $characters))->map(fn (string $id): int => (int) mb_trim($id))->filter(fn (int $id): bool => $id > 0)->take(300)->all();
        $userId = Character::query()->whereIn('id', $ids)->whereNotNull('user_id')->value('user_id');

        return Character::query()
            ->whereIn('id', $ids)
            ->whereNotNull('user_id')
            ->where('user_id', $userId)
            ->with('characterStatus.solarsystem:id,name')
            ->withExists(['esiTokens as may_set_waypoints' => function (Builder $query): void {
                assert($query instanceof EsiTokenBuilder);
                $query->hasWaypointScopes();
            }])
            ->orderBy('name')
            ->get();
    }
}
