<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * 28 Dec: a corporation or alliance that belongs to a bigger group (its farm or holding
 * corporation), as the map's members know it: "NV Holdings" is NoVac.
 *
 * @property int $id
 * @property int $map_id
 * @property string $group_name
 * @property string $member_name
 * @property string|null $created_by_name
 * @property-read CarbonImmutable $created_at
 */
final class IntelGroupMember extends Model
{
    /** The big ones, offered before anything was linked. */
    public const array KNOWN_GROUPS = ['NoVac', 'Lazerhawks', 'Hard Knocks', 'Outfit 418'];

    /**
     * @return array<string, string> the group by the member's lower-case name
     */
    public static function groupsFor(int $mapId): array
    {
        return self::query()
            ->where('map_id', $mapId)
            ->get(['member_name', 'group_name'])
            ->mapWithKeys(fn (self $member): array => [mb_strtolower($member->member_name) => $member->group_name])
            ->all();
    }
}
