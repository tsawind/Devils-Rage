<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * 31 Dec: a pilot and a ship type it was on a kill with, counted as the kills come in.
 *
 * @property int $character_id
 * @property int $ship_type_id
 * @property int $kills
 * @property int $losses
 * @property int $last_solarsystem_id
 * @property CarbonImmutable $last_at
 */
final class PilotShip extends Model
{
    /** Older than this says little about what somebody flies now. */
    public const int KEEP_DAYS = 90;

    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'character_id';

    protected function casts(): array
    {
        return [
            'character_id' => 'integer',
            'ship_type_id' => 'integer',
            'kills' => 'integer',
            'losses' => 'integer',
            'last_solarsystem_id' => 'integer',
            'last_at' => 'immutable_datetime',
        ];
    }
}
