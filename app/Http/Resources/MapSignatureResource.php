<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Signature;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Signature
 */
final class MapSignatureResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'signature_id' => $this->signature_id,
            'alias' => $this->alias,
            // Patch 13: the jump is linked to the hole you armed.
            ...$this->resource->armedPayload(),
            'is_static' => (bool) $this->is_static,
            'is_wandering' => (bool) $this->is_wandering,
            'scan_level' => $this->scan_level,
            'map_solarsystem_id' => $this->map_solarsystem_id,
            'target_class' => $this->signatureType?->target_class,
            'extra' => $this->signatureType?->extra,
            'wormhole' => $this->wormhole?->toResource(WormholeResource::class),
            'signature_category' => $this->getSignatureCategory(),
            // The jump prompt reads these under the same names as the signature list.
            'signature_category_id' => $this->signature_category_id,
            'lifetime' => $this->lifetime,
            'lifetime_updated_at' => $this->lifetime_updated_at,
            'ship_size' => $this->ship_size,
            'signature_type' => $this->signatureType?->toResource(SignatureTypeResource::class),
            'raw_type_name' => $this->getRawTypeName(),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'lifetime_status' => $this->lifetime,
            'lifetime_status_updated_at' => $this->lifetime_updated_at,
            'mass_status' => $this->mass_status,
            'map_connection_id' => $this->map_connection_id,
            'map_connection' => $this->whenLoaded('mapConnection', fn () => $this->mapConnection->toResource(MapConnectionResource::class)),
        ];
    }

    private function getSignatureCategory(): ?array
    {
        if ($this->signatureType === null) {
            return null;
        }

        return [
            'id' => $this->signatureType->category->id,
            'name' => $this->signatureType->category->name,
        ];
    }

    private function getRawTypeName(): ?string
    {
        if ($this->signatureType !== null) {
            return null;
        }

        return $this->raw_type_name;
    }
}
