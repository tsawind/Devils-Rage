<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * 29 Dec: a ship in a wormhole on the map that isn't ours, by its name and type ("P-2",
 * Prospect), and when it was (and wasn't) on a scan. An empty name: only seen on combat probes.
 *
 * @property int $id
 * @property int $map_id
 * @property string $ship_name
 * @property string $ship_type
 * @property string|null $pilot_name
 * @property int|null $pilot_id
 * @property bool $ours someone said it's one of ours: never shown again
 * @property int $last_solarsystem_id
 * @property list<array{at: string, seen: bool, system: int, by: string|null}> $sightings
 * @property CarbonImmutable $last_seen_at
 * @property-read CarbonImmutable $created_at
 * @property-read CarbonImmutable $updated_at
 */
final class MapVisitor extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ours' => 'boolean',
            'pilot_id' => 'integer',
            'last_solarsystem_id' => 'integer',
            'sightings' => 'array',
            'last_seen_at' => 'immutable_datetime',
        ];
    }
}
