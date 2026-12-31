<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Events\MapSolarsystems\IntelChangedEvent;
use App\Http\Requests\StoreLocalScanRequest;
use App\Models\Character;
use App\Models\IntelEntry;
use App\Models\Map;
use App\Models\User;
use App\Support\LocalScan;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * 31 Dec: Local member lists pasted into the map (or copied in EVE with the app open).
 */
final class LocalScanController extends Controller
{
    private const int KEEP_HOURS = 24;

    /** The lists of the last day, newest first. Members only, like the watch board. */
    public function index(Map $map): JsonResponse
    {
        Gate::authorize('viewCharacters', $map);

        $entries = IntelEntry::query()
            ->where('map_id', $map->id)
            ->where('kind', 'local')
            ->where('created_at', '>', now()->subHours(self::KEEP_HOURS))
            ->latest('id')
            ->limit(20)
            ->get();

        return response()->json(['scans' => $entries->map($this->payload(...))->all()]);
    }

    public function store(StoreLocalScanRequest $request, Map $map, LocalScan $scan, #[CurrentUser] User $user): JsonResponse
    {
        $names = LocalScan::names((string) $request->validated('text'));
        if ($names === null) {
            return response()->json(['message' => 'That isn\'t a Local list. Click a name in Local, press Ctrl+A, then Ctrl+C.'], 422);
        }
        $solarsystemId = $request->validated('solarsystem_id') === null ? null : (int) $request->validated('solarsystem_id');
        $previous = $solarsystemId === null ? null : IntelEntry::query()
            ->where('map_id', $map->id)
            ->where('solarsystem_id', $solarsystemId)
            ->where('kind', 'local')
            ->latest('id')
            ->first();
        $data = $scan->read($map, $names, $previous, $request->validated('pilot'));
        if ($data === null) {
            return response()->json(['message' => 'EVE knows none of these names. If they are right, its lookup may be down: try again in a minute.'], 422);
        }

        $character = $user->active_character;
        $entry = new IntelEntry([
            'map_id' => $map->id,
            'solarsystem_id' => $solarsystemId,
            'kind' => 'local',
            'body' => null,
            'data' => $data,
            'author_name' => $character instanceof Character ? ($character->seat_main_name ?? $character->name) : $user->name,
        ]);
        // Without a system there's nothing to keep it under.
        if ($solarsystemId !== null) {
            $entry->save();
            IntelChangedEvent::dispatch($map->id);
        }

        return response()->json(['scan' => $this->payload($entry)], $solarsystemId === null ? 200 : 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(IntelEntry $entry): array
    {
        return [
            ...($entry->data ?? []),
            'entry_id' => $entry->exists ? $entry->id : null,
            'solarsystem_id' => $entry->getAttribute('solarsystem_id'),
            'by' => $entry->author_name,
            'at' => ($entry->exists ? $entry->created_at : now())->toIso8601String(),
        ];
    }
}
