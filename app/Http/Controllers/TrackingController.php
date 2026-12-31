<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Tracking\CloneWakeAction;
use App\Actions\Tracking\StoreTrackingAction;
use App\Data\TrackingData;
use Illuminate\Http\RedirectResponse;
use Throwable;

final class TrackingController extends Controller
{
    /**
     * @throws Throwable
     */
    public function store(TrackingData $data, StoreTrackingAction $action): RedirectResponse
    {
        // 30 Dec: one of your pilots died or clone jumped there: there's no hole to draw.
        if (CloneWakeAction::explains(auth()->id() === null ? null : (int) auth()->id(), $data->from_map_solarsystem_id, $data->to_solarsystem_id)) {
            return back();
        }

        $action->handle($data);

        return back();
    }
}
