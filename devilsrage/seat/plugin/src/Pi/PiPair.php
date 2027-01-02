<?php

declare(strict_types=1);

namespace DevilsRage\Seat\Pi;

/**
 * 1 Jan 2027: P0 → P2 colonies drawn on the corp's scans. Finds, for two raws on one planet, the
 * best pair of hotspots one setup can reach, and draws the corp's standard weekly setup on them:
 * two extractors with 6 heads each, 4 basic and 2 advanced factories, 2 storages for the raw and a
 * launchpad, with any-input routes (every storage and the launchpad feed every factory).
 *
 * The far extractor sits on one long link: power is what limits how far, so the pair may be
 * about 2,300 km apart with all 12 heads, and further with one or two fewer.
 *
 * Plain PHP, no database: tested on its own.
 */
final class PiPair
{
    /** P2 → its two P1 (EVE's planetSchematics, Dec 2026). Each: 40 + 40 → 5 an hour. */
    public const P2_OF = [
        9838 => [2389, 3645], 9832 => [2390, 3645], 9830 => [2389, 2390], 3691 => [2390, 3683], 2317 => [2392, 3683],
        3697 => [2392, 9828], 9840 => [2389, 2401], 2328 => [2398, 3645], 3689 => [2398, 2399], 3828 => [2398, 2400],
        44 => [2399, 2400], 9836 => [2400, 2401], 9842 => [2401, 9828], 2463 => [2393, 2398], 2329 => [2396, 2399],
        2327 => [2397, 9828], 3775 => [2393, 3779], 3693 => [2393, 2395], 15317 => [2395, 3779], 3725 => [2395, 2396],
        3695 => [2396, 2397], 2319 => [2393, 3645], 2312 => [3683, 3779], 2321 => [2392, 2397],
    ];

    public const ADVANCED = [700, 500];

    public const ADVANCED_IN = 40;

    public const ADVANCED_OUT = 5;

    /** Slots round the launchpad: 2 storages, 4 basic, 2 advanced. */
    private const SLOTS = 8;

    /** Extractors of one colony stand at least this far apart (km). */
    private const APART_KM = 60.0;

    /**
     * Mean heat within `radius` (radians) of every cell, NAN where too little was seen.
     *
     * @return list<float>
     */
    public static function smooth(string $cells, float $radius): array
    {
        $w = PiScan::GRID_W;
        $h = PiScan::GRID_H;
        // Running sums along each row, two turns long, so a stretch over longitude 0 is one subtraction.
        $sums = $counts = [];
        for ($r = 0; $r < $h; $r++) {
            $s = $c = [0];
            for ($i = 0, $a = 0, $n = 0; $i < 3 * $w; $i++) {
                $v = ord($cells[$r * $w + $i % $w]);
                if ($v !== PiScan::UNSEEN) {
                    $a += $v - 1;
                    $n++;
                }
                $s[] = $a;
                $c[] = $n;
            }
            $sums[$r] = $s;
            $counts[$r] = $c;
        }
        $step = M_PI / $h;
        $rows = (int) ceil($radius / $step);
        $out = array_fill(0, $w * $h, NAN);
        for ($r = 0; $r < $h; $r++) {
            $t1 = ($r + 0.5) * $step;
            $wide = [];
            $all = 0;
            for ($q = max(0, $r - $rows); $q <= min($h - 1, $r + $rows); $q++) {
                $t2 = ($q + 0.5) * $step;
                $x = (cos($radius) - cos($t1) * cos($t2)) / (sin($t1) * sin($t2));
                if ($x >= 1) {
                    continue;
                }
                $half = $x <= -1 ? intdiv($w, 2) - 1 : (int) floor(acos($x) / (2 * M_PI) * $w);
                $wide[$q] = $half;
                $all += 2 * $half + 1;
            }
            for ($col = 0; $col < $w; $col++) {
                $a = $n = 0;
                foreach ($wide as $q => $half) {
                    $from = $w + $col - $half;
                    $to = $w + $col + $half + 1;
                    $a += $sums[$q][$to] - $sums[$q][$from];
                    $n += $counts[$q][$to] - $counts[$q][$from];
                }
                if ($n > 0 && $n >= 0.7 * $all) {
                    $out[$r * $w + $col] = $a / $n / 250;
                }
            }
        }

        return $out;
    }

    /**
     * How a planet's scans (they share one frame) lie on EVE's map: where the corp's heads, each on
     * its own raw, sit hottest together. Like PiHistory::tie, with every raw at once.
     *
     * @param  list<array{0: string, 1: list<array{0: float, 1: float}>}>  $raws  cells and heads
     * @return array{shift: int, mirrored: bool, z: float, next_z: float, heads: int}|null
     */
    public static function tie(array $raws): ?array
    {
        $w = PiScan::GRID_W;
        $points = [];
        foreach ($raws as $n => [, $heads]) {
            foreach ($heads as [$lat, $lon]) {
                $points[] = [$n, (int) min(PiScan::GRID_H - 1, max(0, floor($lat / M_PI * PiScan::GRID_H))), (int) min($w - 1, floor(fmod(fmod($lon, 2 * M_PI) + 2 * M_PI, 2 * M_PI) / (2 * M_PI) * $w))];
            }
        }
        if (count($points) < 6) {
            return null;
        }
        $all = [];
        foreach ([false, true] as $mirrored) {
            for ($s = 0; $s < $w; $s++) {
                $sum = $seen = 0;
                foreach ($points as [$n, $row, $col]) {
                    $v = ord($raws[$n][0][$row * $w + (($mirrored ? $w - 1 - $col : $col) + $s) % $w]);
                    if ($v !== PiScan::UNSEEN) {
                        $sum += $v - 1;
                        $seen++;
                    }
                }
                $all[] = [$s, $mirrored, $seen * 2 >= count($points) ? $sum / $seen / 250 : 0.0];
            }
        }
        $scores = array_column($all, 2);
        $mean = array_sum($scores) / count($scores);
        $sd = sqrt(max(1e-12, array_sum(array_map(fn (float $v): float => ($v - $mean) ** 2, $scores)) / count($scores)));
        usort($all, fn (array $x, array $y): int => $y[2] <=> $x[2]);
        [$shift, $mirrored, $top] = $all[0];
        $next = $mean;
        foreach ($all as $f) {
            if ($f[1] !== $mirrored || abs(fmod($f[0] - $shift + 540, 360) - 180) > 20) {
                $next = $f[2];
                break;
            }
        }

        return ['shift' => $shift, 'mirrored' => $mirrored, 'z' => round(($top - $mean) / $sd, 2), 'next_z' => round(($next - $mean) / $sd, 2), 'heads' => count($points)];
    }

    /**
     * A scan turned onto EVE's map (so its cells can be read by EVE's latitude and longitude).
     *
     * @param  array{shift: int, mirrored: bool}  $tie
     */
    public static function inEve(string $cells, array $tie): string
    {
        $w = PiScan::GRID_W;
        $out = $cells;
        for ($r = 0; $r < PiScan::GRID_H; $r++) {
            for ($c = 0; $c < $w; $c++) {
                $out[$r * $w + $c] = $cells[$r * $w + (($tie['mirrored'] ? $w - 1 - $c : $c) + $tie['shift']) % $w];
            }
        }

        return $out;
    }

    /**
     * The best separate spots for one extractor's heads.
     *
     * @param  list<array{0: float, 1: float}>  $avoid  heads already pulling this raw: the ground is shared
     * @return list<array{lat: float, lon: float, heat: float}> best first
     */
    public static function spots(string $cells, float $headRadius, array $avoid = [], int $most = 40): array
    {
        // Six heads side by side: one in the middle, five round it.
        $cluster = 3 * $headRadius;
        $smooth = self::smooth($cells, max($cluster, 1.5 * M_PI / 180));
        arsort($smooth);
        $out = [];
        foreach ($smooth as $i => $heat) {
            if (is_nan($heat)) {
                continue;
            }
            $lat = (intdiv($i, PiScan::GRID_W) + 0.5) / PiScan::GRID_H * M_PI;
            // EVE builds nothing near the poles.
            if ($lat < 0.12 || $lat > M_PI - 0.12) {
                continue;
            }
            $lon = ($i % PiScan::GRID_W + 0.5) / PiScan::GRID_W * 2 * M_PI;
            foreach ($avoid as [$aLat, $aLon]) {
                if (abs($aLat - $lat) < $cluster + $headRadius && PiLayout::distance($lat, $lon, $aLat, $aLon) < $cluster + $headRadius) {
                    continue 2;
                }
            }
            foreach ($out as $s) {
                if (abs($s['lat'] - $lat) < $cluster && PiLayout::distance($lat, $lon, $s['lat'], $s['lon']) < $cluster) {
                    continue 2;
                }
            }
            $out[] = ['lat' => $lat, 'lon' => $lon, 'heat' => $heat];
            if (count($out) >= $most) {
                break;
            }
        }

        return $out;
    }

    /**
     * The best pair: the weaker line decides what the colony makes, so it's judged by that one.
     *
     * @param  list<array{lat: float, lon: float, heat: float}>  $as
     * @param  list<array{lat: float, lon: float, heat: float}>  $bs
     * @return array{a: array{lat: float, lon: float, heat: float}, b: array{lat: float, lon: float, heat: float}, km: float, heads: array{0: int, 1: int}, score: float}|null
     */
    public static function best(array $as, array $bs, float $radiusKm, int $level = 5): ?array
    {
        $best = null;
        foreach ($as as $a) {
            foreach ($bs as $b) {
                $low = min($a['heat'], $b['heat']);
                if ($best !== null && $low < $best['score'] - 1e-9) {
                    continue;
                }
                $km = PiLayout::distance($a['lat'], $a['lon'], $b['lat'], $b['lon']) * $radiusKm;
                if ($km < self::APART_KM) {
                    continue;
                }
                $heads = self::heads($km, $a['heat'] >= $b['heat'], $level);
                if ($heads === null) {
                    continue;
                }
                $score = $low * min($heads) / 6;
                if ($best === null || $score > $best['score'] + 1e-9 || ($score > $best['score'] - 1e-9 && $km < $best['km'])) {
                    $best = ['a' => $a, 'b' => $b, 'km' => $km, 'heads' => $heads, 'score' => $score];
                }
            }
        }

        return $best;
    }

    /**
     * Heads each line can have with the extractors `km` apart (the hotter line gives one up first).
     *
     * @return array{0: int, 1: int}|null
     */
    public static function heads(float $km, bool $aHotter, int $level = 5): ?array
    {
        [$power, $cpu] = PiLayout::CC[$level];
        foreach ([[6, 6], $aHotter ? [5, 6] : [6, 5], [5, 5]] as $heads) {
            [$p, $c] = self::load($km, array_sum($heads));
            if ($p <= $power && $c <= $cpu) {
                return $heads;
            }
        }

        return null;
    }

    /**
     * Power and CPU with the extractors about `km` apart.
     *
     * @return array{0: float, 1: float}
     */
    public static function load(float $km, int $heads): array
    {
        $ring = PiLayout::ringKm(self::SLOTS);
        $links = array_merge(array_fill(0, self::SLOTS, $ring), [PiLayout::SPACING_KM, max(PiLayout::SPACING_KM, $km - 2 * $ring - PiLayout::SPACING_KM)]);

        return self::cost($links, $heads);
    }

    /**
     * @param  list<float>  $links  lengths in km
     * @return array{0: float, 1: float}
     */
    private static function cost(array $links, int $heads): array
    {
        $out = [];
        foreach ([0, 1] as $i) {
            $out[$i] = 2 * PiLayout::ECU[$i] + $heads * PiLayout::HEAD[$i] + PiLayout::LAUNCHPAD[$i] + 2 * PiLayout::STORAGE[$i] + 4 * PiLayout::BASIC[$i] + 2 * self::ADVANCED[$i];
            foreach ($links as $km) {
                $out[$i] += PiLayout::LINK[$i] + PiLayout::LINK[$i + 2] * $km;
            }
        }

        return $out;
    }

    /**
     * The colony as an EVE template.
     *
     * @param  array{planet_type_id: int, radius_km: float, a: array{lat: float, lon: float}, b: array{lat: float, lon: float},
     *               heads: array{0: int, 1: int}, types: array{ecu: int, launchpad: int, storage: int, basic: int, advanced: int},
     *               p0: array{0: int, 1: int}, p1: array{0: int, 1: int}, p2: int, cc_level?: int, comment?: string}  $o
     * @return array{template: array<string, mixed>, power: float, cpu: float}
     */
    public static function layout(array $o): array
    {
        $radius = (float) $o['radius_km'];
        $ring = PiLayout::ringKm(self::SLOTS);
        $near = $ring + PiLayout::SPACING_KM;
        $a = [$o['a']['lat'], $o['a']['lon']];
        $b = [$o['b']['lat'], $o['b']['lon']];
        $km = PiLayout::distance($a[0], $a[1], $b[0], $b[1]) * $radius;
        $to = PiLayout::bearing($a[0], $a[1], $b[0], $b[1]);
        // Between the two, near the first; beside them when there's no room between.
        $hub = $km >= 2 * $near
            ? PiLayout::move($a[0], $a[1], $to, $near, $radius)
            : PiLayout::move($a[0], $a[1], $to + acos(min(1.0, $km / 2 / $near)), $near, $radius);
        $slot = 2 * M_PI / self::SLOTS;
        $first = PiLayout::bearing($hub[0], $hub[1], $a[0], $a[1]);
        $turn = fmod(PiLayout::bearing($hub[0], $hub[1], $b[0], $b[1]) - $first + 4 * M_PI, 2 * M_PI);
        $second = max(1, min(self::SLOTS - 1, (int) round($turn / $slot)));

        $pins = [];
        $pin = function (int $type, array $at, ?int $product = null, int $heads = 0) use (&$pins): int {
            $pins[] = ['H' => $heads, 'La' => round($at[0], 5), 'Lo' => round($at[1], 5), 'S' => $product, 'T' => $type];

            return count($pins);
        };
        $at = fn (int $k): array => PiLayout::move($hub[0], $hub[1], $first + $k * $slot, $ring, $radius);
        $t = $o['types'];
        $pad = $pin($t['launchpad'], $hub);
        $stores = [$pin($t['storage'], $at(0)), $pin($t['storage'], $at($second))];
        $ecus = [$pin($t['ecu'], $a, $o['p0'][0], $o['heads'][0]), $pin($t['ecu'], $b, $o['p0'][1], $o['heads'][1])];
        $free = array_values(array_diff(range(1, self::SLOTS - 1), [$second]));
        $basics = [];
        foreach (array_slice($free, 0, 4) as $n => $k) {
            $basics[] = [$pin($t['basic'], $at($k), $o['p1'][$n % 2]), $n % 2];
        }
        $advanced = [];
        foreach (array_slice($free, 4) as $k) {
            $advanced[] = $pin($t['advanced'], $at($k), $o['p2']);
        }

        $links = [];
        $link = function (int $from, int $to) use (&$links): void {
            $links[] = ['D' => $to, 'Lv' => 0, 'S' => $from];
        };
        foreach ($stores as $s) {
            $link($pad, $s);
        }
        foreach ([0, 1] as $i) {
            $link($stores[$i], $ecus[$i]);
        }
        foreach (array_merge(array_column($basics, 0), $advanced) as $factory) {
            $link($pad, $factory);
        }

        $routes = [];
        $route = function (array $path, int $type, int $quantity) use (&$routes): void {
            $routes[] = ['P' => $path, 'Q' => $quantity, 'T' => $type];
        };
        foreach ([0, 1] as $i) {
            $route([$ecus[$i], $stores[$i]], $o['p0'][$i], 1000);
        }
        // From every storage and the launchpad, whatever lands where.
        $from = [[$pad], [$stores[0], $pad], [$stores[1], $pad]];
        foreach ($basics as [$factory, $i]) {
            foreach ($from as $path) {
                $route([...$path, $factory], $o['p0'][$i], PiLayout::BASIC_IN);
            }
            $route([$factory, $pad], $o['p1'][$i], PiLayout::BASIC_OUT);
        }
        foreach ($advanced as $factory) {
            foreach ($o['p1'] as $p1) {
                foreach ($from as $path) {
                    $route([...$path, $factory], $p1, self::ADVANCED_IN);
                }
            }
            $route([$factory, $pad], $o['p2'], self::ADVANCED_OUT);
        }

        $lengths = [];
        foreach ($links as $l) {
            $lengths[] = PiLayout::distance($pins[$l['S'] - 1]['La'], $pins[$l['S'] - 1]['Lo'], $pins[$l['D'] - 1]['La'], $pins[$l['D'] - 1]['Lo']) * $radius;
        }
        [$power, $cpu] = self::cost($lengths, array_sum($o['heads']));

        return [
            'template' => [
                'CmdCtrLv' => $o['cc_level'] ?? 5,
                'Cmt' => $o['comment'] ?? 'Devil\'s Rage P2 layout',
                'Diam' => round(2 * $radius, 1),
                'L' => $links,
                'P' => $pins,
                'Pln' => $o['planet_type_id'],
                'R' => $routes,
            ],
            'power' => $power,
            'cpu' => $cpu,
        ];
    }
}
