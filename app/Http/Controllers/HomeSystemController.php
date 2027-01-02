<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\MapSolarsystem\StoreMapSolarsystemAction;
use App\Models\Map;
use App\Support\Broadcasting\MapBroadcaster;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class HomeSystemController extends Controller
{
    public function store(Request $request, Map $map, MapBroadcaster $mapBroadcaster): RedirectResponse
    {
        Gate::authorize('update', $map);

        $validated = $request->validate([
            'solarsystem_id' => ['nullable', 'integer', Rule::exists('map_solarsystems', 'solarsystem_id')->where('map_id', $map->id)],
        ]);

        $map->update(['home_solarsystem_id' => $validated['solarsystem_id']]);

        $mapBroadcaster->metadataUpdated($map);

        return back();
    }

    /**
     * 1 Jan 2027: an empty map asks which system you live in. It goes on the map as its home
     * (which no clear ever takes off).
     */
    public function settle(Request $request, Map $map, StoreMapSolarsystemAction $store, MapBroadcaster $mapBroadcaster): RedirectResponse
    {
        Gate::authorize('update', $map);

        $grid = (int) config('map.grid_size');
        $validated = $request->validate([
            'solarsystem_id' => ['required', 'integer', Rule::exists('solarsystems', 'id')],
            'position_x' => ['required', Rule::numeric()->min($grid)->max((int) config('map.max_size.x') - $grid)],
            'position_y' => ['required', Rule::numeric()->min($grid)->max((int) config('map.max_size.y') - $grid)],
        ]);

        $store->handle($map, $validated);
        $map->update(['home_solarsystem_id' => (int) $validated['solarsystem_id']]);

        $mapBroadcaster->metadataUpdated($map);

        return back();
    }
}
