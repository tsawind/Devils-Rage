<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\EsiScope;

/**
 * 30 Dec: an ally picks what a character shares on SeAT (location, skills, fittings, fleets…). The
 * mapper's own login then asks EVE for those groups only, not for everything it can use. The
 * groups are SeAT's (devilsrage/seat/plugin AccessScopes).
 */
final class SharedScopes
{
    private const array GROUPS = [
        'location' => ['esi-location.', 'esi-ui.', 'esi-universe.read_structures', 'esi-search.search_structures'],
        'skills' => ['esi-skills.', 'esi-clones.'],
        'fittings' => ['esi-fittings.'],
        'fleets' => ['esi-fleets.'],
        'mail' => ['esi-mail.'],
        'other' => ['esi-characters.read_fatigue', 'esi-characters.read_standings', 'esi-corporations.read_standings'],
    ];

    /**
     * The permissions the mapper asks for by default that these groups cover.
     *
     * @param  list<string>  $groups
     * @return list<string>
     */
    public static function for(array $groups): array
    {
        $prefixes = array_merge(...array_values(array_intersect_key(self::GROUPS, array_flip($groups))));

        return EsiScope::query()->where('is_default', true)->pluck('name')
            ->filter(fn (string $name): bool => $name === 'publicData' || array_any($prefixes, fn (string $prefix): bool => str_starts_with($name, $prefix)))
            ->values()
            ->all();
    }
}
