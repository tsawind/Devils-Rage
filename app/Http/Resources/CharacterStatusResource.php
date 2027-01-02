<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Actions\Tracking\CloneWakeAction;
use App\Models\CharacterStatus;
use App\Models\StructureName;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Throwable;

/**
 * @mixin CharacterStatus
 */
final class CharacterStatusResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     *
     * @throws Throwable
     */
    public function toArray(Request $request): array
    {
        return [
            'solarsystem_id' => $this->solarsystem_id,
            'station_id' => $this->station_id,
            'structure_id' => $this->structure_id,
            // 20 Nov: the citadel's name, once a pilot with Structure names has read it.
            'structure_name' => StructureName::nameOf($this->structure_id),
            'ship_name' => $this->ship_name,
            'ship_type' => $this->shipType?->toResource(TypeResource::class),
            'is_online' => $this->is_online,
            // 1 Jan: on the map because the desktop app sees the client (no ship without an EVE login).
            'from_app' => $this->app_seen_at !== null,
            // 30 Dec: died or clone jumped moments ago (always docked).
            'woke_up' => $this->station_id || $this->structure_id ? CloneWakeAction::woke($this->character_id) : null,
            'last_online_at' => $this->last_online_at,
        ];
    }
}
