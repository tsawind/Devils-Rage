<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Events\MapSolarsystems\IntelChangedEvent;
use App\Http\Requests\CombatScanRequest;
use App\Http\Requests\UpdateMapVisitorRequest;
use App\Models\MapSolarsystem;
use App\Models\MapVisitor;
use App\Support\VisitorTracker;
use Illuminate\Http\JsonResponse;

/**
 * 29 Dec: the watch board's visitors: whose ship it is, "that's ours", and the ships on a
 * combat scan (D-scans come in through the system's intel). See VisitorTracker.
 */
final class MapVisitorController extends Controller
{
    public function update(UpdateMapVisitorRequest $request, MapVisitor $mapVisitor): JsonResponse
    {
        $mapVisitor->update($request->validated());
        IntelChangedEvent::dispatch($mapVisitor->map_id);

        return response()->json(['ok' => true]);
    }

    public function combatScan(CombatScanRequest $request, MapSolarsystem $mapSolarsystem): JsonResponse
    {
        VisitorTracker::combatScan($mapSolarsystem, (string) $request->validated('body'), $request->validated('pilot'));
        IntelChangedEvent::dispatch($mapSolarsystem->map_id);

        return response()->json(['ok' => true], 201);
    }
}
