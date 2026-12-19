<?php

declare(strict_types=1);

namespace DevilsRage\Seat\Pi;

/**
 * 18 Dec (Tsa: "Can you notice the changes compared to the amount of extraction we have done, the
 * placements of the extractor heads, the regeneration of the hotspots, over the time we have been
 * doing the scans?"): one planet's resource scans over time, side by side.
 *
 * The sky-locked scanner starts each planet's longitude 0 wherever its sky started, and a sky can
 * be restarted, so scans of the same planet are first lined up with the newest one: the longitude
 * shift (and mirroring) where their heat agrees best. Then: the hot spots of each date, how hot
 * each spot was on every date, and where it cooled or warmed between dates.
 *
 * Where the corp's extractor heads are (EVE's own coordinates) is a separate question, the "tie":
 * the shift where the heads of that raw sit hottest. It's a few degrees out at best (17 Dec), so
 * heads are only drawn when it's clear.
 *
 * Pure PHP on PiScan grids (360 × 180 one-byte cells, 0 = not seen).
 */
final class PiHistory
{
    private const W = PiScan::GRID_W;

    private const H = PiScan::GRID_H;

    /** Heat 0 … 1 of a cell, or null where unseen. */
    private static function heat(string $bytes, int $row, int $col): ?float
    {
        $v = ord($bytes[$row * self::W + (($col % self::W) + self::W) % self::W]);

        return $v === PiScan::UNSEEN ? null : ($v - 1) / 250;
    }

    /** A grid's 4° blocks (90 × 45): mean heat, or null where under half is seen. @return array<int, array<int, float|null>> */
    private static function blocks(string $bytes): array
    {
        $out = [];
        for ($br = 0; $br < 45; $br++) {
            for ($bc = 0; $bc < 90; $bc++) {
                $sum = 0.0;
                $n = 0;
                for ($r = $br * 4; $r < $br * 4 + 4; $r++) {
                    for ($c = $bc * 4; $c < $bc * 4 + 4; $c++) {
                        $h = self::heat($bytes, $r, $c);
                        if ($h !== null) {
                            $sum += $h;
                            $n++;
                        }
                    }
                }
                $out[$br][$bc] = $n >= 8 ? $sum / $n : null;
            }
        }

        return $out;
    }

    /**
     * Correlation of two block grids with `b` shifted by `shift` blocks (and mirrored), weighted
     * by each row's real size.
     *
     * @param array<int, array<int, float|null>> $a
     * @param array<int, array<int, float|null>> $b
     */
    private static function blockCorr(array $a, array $b, int $shift, bool $mirrored): float
    {
        $sw = $sa = $sb = $saa = $sbb = $sab = 0.0;
        for ($r = 0; $r < 45; $r++) {
            $w = sin(($r + 0.5) / 45 * M_PI);
            for ($c = 0; $c < 90; $c++) {
                $x = $a[$r][$c];
                if ($x === null) {
                    continue;
                }
                $src = $mirrored ? (90 - 1 - $c + $shift) : ($c - $shift);
                $y = $b[$r][(($src % 90) + 90) % 90];
                if ($y === null) {
                    continue;
                }
                $sw += $w;
                $sa += $w * $x;
                $sb += $w * $y;
                $saa += $w * $x * $x;
                $sbb += $w * $y * $y;
                $sab += $w * $x * $y;
            }
        }
        if ($sw < 50) {
            return -1.0;
        }
        $va = $saa - $sa * $sa / $sw;
        $vb = $sbb - $sb * $sb / $sw;
        if ($va <= 1e-9 || $vb <= 1e-9) {
            return -1.0;
        }

        return ($sab - $sa * $sb / $sw) / sqrt($va * $vb);
    }

    /**
     * How to line `other` up with `ref`: shift in degrees of longitude (0 … 359) and mirroring,
     * the correlation there, and the best correlation more than 20° away (how clear it is).
     *
     * @return array{shift: int, mirrored: bool, corr: float, next: float}
     */
    public static function align(string $ref, string $other): array
    {
        $a = self::blocks($ref);
        $b = self::blocks($other);
        $all = [];
        foreach ([false, true] as $m) {
            for ($s = 0; $s < 90; $s++) {
                $all[] = [$s * 4, $m, self::blockCorr($a, $b, $s, $m)];
            }
        }
        usort($all, fn ($x, $y) => $y[2] <=> $x[2]);
        [$shift, $mirrored, $corr] = $all[0];
        $next = -1.0;
        foreach ($all as $f) {
            $d = abs(fmod($f[0] - $shift + 540, 360) - 180);
            if ($f[1] !== $mirrored || $d > 20) {
                $next = $f[2];
                break;
            }
        }
        // Then to the degree, on the full grid, within ±3°.
        $best = [$shift, self::fullCorr($ref, $other, $shift, $mirrored)];
        for ($s = $shift - 3; $s <= $shift + 3; $s++) {
            $deg = (($s % 360) + 360) % 360;
            $c = self::fullCorr($ref, $other, $deg, $mirrored);
            if ($c > $best[1]) {
                $best = [$deg, $c];
            }
        }

        return ['shift' => $best[0], 'mirrored' => $mirrored, 'corr' => round($best[1], 4), 'next' => round($next, 4)];
    }

    private static function fullCorr(string $a, string $b, int $shift, bool $mirrored): float
    {
        $sw = $sa = $sb = $saa = $sbb = $sab = 0.0;
        for ($r = 0; $r < self::H; $r += 2) {
            $w = sin(($r + 0.5) / self::H * M_PI);
            for ($c = 0; $c < self::W; $c += 2) {
                $x = self::heat($a, $r, $c);
                if ($x === null) {
                    continue;
                }
                $y = self::heat($b, $r, $mirrored ? (self::W - 1 - $c + $shift) : ($c - $shift));
                if ($y === null) {
                    continue;
                }
                $sw += $w;
                $sa += $w * $x;
                $sb += $w * $y;
                $saa += $w * $x * $x;
                $sbb += $w * $y * $y;
                $sab += $w * $x * $y;
            }
        }
        $va = $saa - $sa * $sa / max($sw, 1e-9);
        $vb = $sbb - $sb * $sb / max($sw, 1e-9);

        return ($sw < 50 || $va <= 1e-9 || $vb <= 1e-9) ? -1.0 : ($sab - $sa * $sb / $sw) / sqrt($va * $vb);
    }

    /** `bytes` moved into the frame it was aligned to (see align). */
    public static function shifted(string $bytes, int $shift, bool $mirrored): string
    {
        $out = str_repeat(chr(PiScan::UNSEEN), self::W * self::H);
        for ($r = 0; $r < self::H; $r++) {
            for ($c = 0; $c < self::W; $c++) {
                $src = $mirrored ? (self::W - 1 - $c + $shift) : ($c - $shift);
                $out[$r * self::W + $c] = $bytes[$r * self::W + (($src % self::W) + self::W) % self::W];
            }
        }

        return $out;
    }

    /**
     * The hot spots: the hottest places (heat ≥ `min`, averaged over 3° round), at least `apart`
     * degrees from each other, hottest first.
     *
     * @return list<array{row: int, col: int, heat: float}>
     */
    public static function spots(string $bytes, float $min = 0.55, int $max = 10, float $apart = 12.0): array
    {
        $cands = [];
        for ($r = 3; $r < self::H - 3; $r += 2) {
            for ($c = 0; $c < self::W; $c += 2) {
                $h = self::around($bytes, $r, $c, 1);
                if ($h !== null && $h >= $min) {
                    $cands[] = [$r, $c, $h];
                }
            }
        }
        usort($cands, fn ($x, $y) => $y[2] <=> $x[2]);
        $out = [];
        foreach ($cands as [$r, $c, $h]) {
            foreach ($out as $o) {
                if (self::degreesApart($r, $c, $o['row'], $o['col']) < $apart) {
                    continue 2;
                }
            }
            $out[] = ['row' => $r, 'col' => $c, 'heat' => round($h, 3)];
            if (count($out) >= $max) {
                break;
            }
        }

        return $out;
    }

    /** Mean heat within `radius` cells of (row, col), or null when under half of them are seen. */
    public static function around(string $bytes, int $row, int $col, int $radius): ?float
    {
        $sum = 0.0;
        $n = 0;
        $all = 0;
        for ($r = max(0, $row - $radius); $r <= min(self::H - 1, $row + $radius); $r++) {
            for ($c = $col - $radius; $c <= $col + $radius; $c++) {
                $all++;
                $h = self::heat($bytes, $r, $c);
                if ($h !== null) {
                    $sum += $h;
                    $n++;
                }
            }
        }

        return $n * 2 >= $all && $n > 0 ? $sum / $n : null;
    }

    /** Great-circle distance in degrees between two cells' centres. */
    public static function degreesApart(int $r1, int $c1, int $r2, int $c2): float
    {
        $la1 = ($r1 + 0.5) / self::H * M_PI;
        $lo1 = ($c1 + 0.5) / self::W * 2 * M_PI;
        $la2 = ($r2 + 0.5) / self::H * M_PI;
        $lo2 = ($c2 + 0.5) / self::W * 2 * M_PI;
        $dot = sin($la1) * cos($lo1) * sin($la2) * cos($lo2) + sin($la1) * sin($lo1) * sin($la2) * sin($lo2) + cos($la1) * cos($la2);

        return rad2deg(acos(max(-1.0, min(1.0, $dot))));
    }

    /**
     * Where the corp's heads of this raw sit hottest on this scan: the shift (and mirroring) that
     * takes an EVE position to the scan's cell, scored as spreads above the typical shift (z) and
     * against the best more than 20° away. Heads: [latitude, longitude] in radians, EVE's way.
     *
     * @param list<array{0: float, 1: float}> $heads
     * @return array{shift: int, mirrored: bool, z: float, next_z: float, heads: int}|null
     */
    public static function tie(string $bytes, array $heads): ?array
    {
        if (count($heads) < 6) {
            return null;
        }
        $all = [];
        foreach ([false, true] as $m) {
            for ($s = 0; $s < 360; $s += 2) {
                $sum = 0.0;
                $n = 0;
                foreach ($heads as [$la, $lo]) {
                    $col = (int) floor(fmod(fmod($lo, 2 * M_PI) + 2 * M_PI, 2 * M_PI) / (2 * M_PI) * self::W);
                    $col = $m ? self::W - 1 - $col : $col;
                    $row = (int) min(self::H - 1, max(0, floor($la / M_PI * self::H)));
                    $h = self::heat($bytes, $row, $col + $s);
                    if ($h !== null) {
                        $sum += $h;
                        $n++;
                    }
                }
                $all[] = [$s, $m, $n * 2 >= count($heads) ? $sum / $n : 0.0];
            }
        }
        $scores = array_column($all, 2);
        $mean = array_sum($scores) / count($scores);
        $sd = sqrt(max(1e-12, array_sum(array_map(fn ($v) => ($v - $mean) ** 2, $scores)) / count($scores)));
        usort($all, fn ($x, $y) => $y[2] <=> $x[2]);
        [$shift, $mirrored, $top] = $all[0];
        $next = $mean;
        foreach ($all as $f) {
            $d = abs(fmod($f[0] - $shift + 540, 360) - 180);
            if ($f[1] !== $mirrored || $d > 20) {
                $next = $f[2];
                break;
            }
        }

        return ['shift' => $shift, 'mirrored' => $mirrored, 'z' => round(($top - $mean) / $sd, 2), 'next_z' => round(($next - $mean) / $sd, 2), 'heads' => count($heads)];
    }

    /** An EVE position in a scan's cells, through a tie. @return array{row: int, col: int} */
    public static function cellOf(float $lat, float $lon, array $tie): array
    {
        $col = (int) floor(fmod(fmod($lon, 2 * M_PI) + 2 * M_PI, 2 * M_PI) / (2 * M_PI) * self::W);
        $col = $tie['mirrored'] ? self::W - 1 - $col : $col;

        return ['row' => (int) min(self::H - 1, max(0, floor($lat / M_PI * self::H))), 'col' => ((($col + $tie['shift']) % self::W) + self::W) % self::W];
    }
}
