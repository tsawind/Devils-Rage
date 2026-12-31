<?php

declare(strict_types=1);

namespace App\Actions\MapSolarsystem;

use App\Models\MapSolarsystem;
use App\Support\Broadcasting\MapBroadcaster;
use Illuminate\Support\Arr;

final readonly class UpdateMapSolarsystemAction
{
    public function __construct(private MapBroadcaster $mapBroadcaster) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(MapSolarsystem $mapSolarsystem, array $data): MapSolarsystem
    {
        $placement_data = Arr::only($data, ['alias', 'position_x', 'position_y', 'pinned', 'combat_color', 'combat_home', 'combat_active', 'combat_started_at', 'combat_previous_color', 'cleanup_return_pending', 'old_aliases', 'name_kept', 'hole_slot_high', 'drifters', 'drifters_at', 'drifters_missed_at']);
        $details_data = Arr::only($data, ['occupier_alias', 'home_of', 'status', 'notes']);

        if ($placement_data !== []) {
            $mapSolarsystem->update($placement_data);
        }

        if ($details_data !== []) {
            // Update the loaded model (not a mass query) so the change is audited.
            $mapSolarsystem->loadMissing('details');
            $mapSolarsystem->details->update($details_data);
        }

        $this->mapBroadcaster->systemsUpserted($mapSolarsystem->map_id, MapSolarsystem::query()
            ->whereKey($mapSolarsystem->id)
            ->with('details')
            ->withCount('signatures', 'wormholeSignatures', 'mapConnections', 'uncategorizedSignatures')
            ->get());

        return $mapSolarsystem;
    }
}
