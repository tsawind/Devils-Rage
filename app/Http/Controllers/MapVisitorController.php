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

    /** 31 Dec: a pilot's ship link copied in EVE, "Name (Helios)": the name goes on that ship. */
    public function pilot(CombatScanRequest $request, MapSolarsystem $mapSolarsystem): JsonResponse
    {
        $visitor = VisitorTracker::namePilot($mapSolarsystem, (string) $request->validated('body'), $request->validated('pilot'));
        if (! $visitor instanceof MapVisitor) {
            return response()->json(['pilot' => null]);
        }
        IntelChangedEvent::dispatch($mapSolarsystem->map_id);

        return response()->json(['pilot' => $visitor->pilot_name, 'type' => $visitor->ship_type, 'ship' => $visitor->ship_name]);
    }

    public function combatScan(CombatScanRequest $request, MapSolarsystem $mapSolarsystem): JsonResponse
    {
        VisitorTracker::combatScan($mapSolarsystem, (string) $request->validated('body'), $request->validated('pilot'));
        IntelChangedEvent::dispatch($mapSolarsystem->map_id);

        return response()->json(['ok' => true], 201);
    }
}
