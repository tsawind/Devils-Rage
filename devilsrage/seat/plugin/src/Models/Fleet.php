<?php

declare(strict_types=1);

namespace DevilsRage\Seat\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 31 Dec: a fleet on the Fleet planner: which ships, how many, and the exact corp fit somebody
 * picked for each (none is ever filled in).
 *
 * @property int $id
 * @property int|null $user_id null: the corp's
 * @property string $name
 * @property string|null $notes
 * @property list<array{fit: int, hull: string|null, count: int}> $ships
 * @property int $position
 */
class Fleet extends Model
{
    protected $table = 'devilsrage_fleets';

    protected $fillable = ['user_id', 'name', 'notes', 'ships', 'position'];

    /** @var array<string, string> */
    protected $casts = ['user_id' => 'integer', 'ships' => 'array', 'position' => 'integer'];
}
