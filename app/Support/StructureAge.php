<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * 28 Dec: about when a structure was put up, from its number. EVE hands these numbers out in
 * order, so a structure's number sits between those of structures put up before and after it.
 * The dates are when EVE Ref's public structure list first held a number that high
 * (data.everef.net/structures); before March 2023 only the first citadels (spring 2016) are
 * known, so those come out within some months.
 */
final class StructureAge
{
    private const array NUMBERS = [
        '2016-05-01' => 1_021_000_000_000,
        '2023-03-15' => 1_041_338_723_539,
        '2023-06-12' => 1_042_101_675_284,
        '2023-09-04' => 1_042_787_483_335,
        '2023-12-04' => 1_043_630_758_189,
        '2024-03-01' => 1_044_532_080_174,
        '2024-06-01' => 1_045_493_510_442,
        '2024-09-01' => 1_046_425_249_285,
        '2024-12-01' => 1_047_374_115_417,
        '2025-03-01' => 1_048_384_718_530,
        '2025-06-01' => 1_049_475_401_532,
        '2025-09-01' => 1_050_506_077_689,
        '2026-12-28' => 1_057_107_975_088,
    ];

    /** From here on the numbers are close together: good to about a week. */
    private const int CLOSE_FROM = 1_041_338_723_539;

    /**
     * @return array{at: string, close: bool}|null
     */
    public static function of(?int $eveId): ?array
    {
        if ($eveId === null || $eveId < 1_020_000_000_000) {
            return null;
        }
        $dates = array_keys(self::NUMBERS);
        $numbers = array_values(self::NUMBERS);
        $last = count($numbers) - 1;
        $at = $last - 1;
        for ($i = 0; $i < $last; $i++) {
            if ($eveId <= $numbers[$i + 1]) {
                $at = $i;
                break;
            }
        }
        $from = CarbonImmutable::parse($dates[$at], 'UTC');
        $days = $from->diffInDays(CarbonImmutable::parse($dates[$at + 1], 'UTC'));
        $share = max(0, ($eveId - $numbers[$at]) / ($numbers[$at + 1] - $numbers[$at]));
        $date = $from->addDays((int) round($share * $days));
        $now = CarbonImmutable::now('UTC');

        return ['at' => ($date->gt($now) ? $now : $date)->toDateString(), 'close' => $eveId >= self::CLOSE_FROM];
    }
}
