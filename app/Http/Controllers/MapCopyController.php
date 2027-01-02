<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Map;
use App\Support\MapCopy;
use App\Support\MapCopyChanges;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Throwable;

/** 1 Jan 2027: a map as the mapper on a member's own PC takes it over (MapCopy). Members and up. */
final class MapCopyController extends Controller
{
    public function show(Request $request, Map $map): JsonResponse
    {
        Gate::authorize('update', $map);

        // Nothing changed since the copy they have: nothing to download.
        if ($request->query('have') === MapCopy::looks($map->id)) {
            return response()->json(['same' => true]);
        }

        return response()->json(MapCopy::of($map));
    }

    /**
     * What a member did on his PC's copy while this mapper was away.
     *
     * @throws Throwable
     */
    public function takeIn(Request $request, Map $map): JsonResponse
    {
        Gate::authorize('update', $map);
        $changes = $request->validate([
            'at' => ['required', 'date'],
            'wormholes' => ['array', 'max:500'],
            'created' => ['array'],
            'created.*' => ['array', 'max:5000'],
            'created.*.*.id' => ['required', 'integer'],
            'changed' => ['array'],
            'changed.*' => ['array', 'max:5000'],
            'changed.*.*.id' => ['required', 'integer'],
            'removed' => ['array'],
            'removed.*' => ['array', 'max:5000'],
            'removed.*.*' => ['integer'],
        ]);

        // Only the parts named above count as checked; the rows themselves go through the models.
        return response()->json(MapCopyChanges::takeIn($map, array_merge($changes, $request->only(['wormholes', 'created', 'changed']))));
    }
}
