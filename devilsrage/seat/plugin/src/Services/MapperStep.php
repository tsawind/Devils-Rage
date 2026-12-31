<?php

declare(strict_types=1);

namespace DevilsRage\Seat\Services;

use Throwable;

/**
 * 30 Dec (Tsa: "do SeAT and the mapper at the same time"): EVE counts SeAT and the mapper as two
 * apps, so a character authorizes each. A login started on Your accounts goes straight on to the
 * mapper's, for the same character and only the permissions it shares, and comes back once.
 */
final class MapperStep
{
    public function __construct(private LoginStatus $logins) {}

    /**
     * Where the login goes on to, or null when this character needs nothing from the mapper (it's
     * Public, doesn't share its location, has a working login there, or the mapper is down).
     *
     * @param  list<string>|null  $groups  what an ally shares; null: everything
     * @param  list<int>  $others  the pilot's other characters
     */
    public function after(int $characterId, ?array $groups, array $others): ?string
    {
        if ($groups !== null && ! in_array('location', $groups, true)) {
            return null;
        }
        try {
            $status = $this->logins->mapper(array_values(array_unique([$characterId, ...$others])), [], $groups === null ? [] : [$characterId => $groups]);
        } catch (Throwable) {
            return null;
        }
        if ($status === null || ($status[$characterId] ?? false)) {
            return null;
        }

        return self::url($characterId, $groups, $this->logins->known() !== []);
    }

    /**
     * @param  list<string>|null  $groups
     */
    public static function url(int $characterId, ?array $groups, bool $known): string
    {
        return rtrim((string) config('devilsrage.mapper_url', ''), '/').'/characters/add-from-seat?'.http_build_query(array_filter([
            'return' => route('devilsrage.your-accounts', ['done' => 1]),
            'character' => $characterId,
            'share' => $groups === null ? null : implode(',', $groups),
            'known' => $known ? 1 : null,
        ]));
    }
}
