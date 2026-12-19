<?php
declare(strict_types=1);
// Run: php devilsrage/seat/plugin/tests/pi-history-test.php (plain PHP, no SeAT needed).
require __DIR__.'/../src/Pi/PiScan.php';
require __DIR__.'/../src/Pi/PiHistory.php';
use DevilsRage\Seat\Pi\PiHistory;
use DevilsRage\Seat\Pi\PiScan;

$fails = 0;
function check(string $what, bool $ok): void { global $fails; echo ($ok ? "ok   " : "FAIL ") . $what . "\n"; if (!$ok) $fails++; }

// A made-up planet: a few warm blobs on a cool background.
function planet(array $blobs, int $shift = 0, bool $mirrored = false, int $unseenFrom = 999): string {
    $out = '';
    for ($r = 0; $r < 180; $r++) {
        for ($c = 0; $c < 360; $c++) {
            $src = $mirrored ? (359 - $c + $shift) : ($c - $shift);
            $src = (($src % 360) + 360) % 360;
            if ($src >= $unseenFrom) { $out .= chr(0); continue; }
            $h = 0.15;
            foreach ($blobs as [$br, $bc, $peak, $size]) {
                $d = PiHistory::degreesApart($r, $src, $br, $bc);
                $h += $peak * exp(-($d * $d) / (2 * $size * $size));
            }
            $out .= chr(PiScan::encodeHeat(min(1.0, $h)));
        }
    }
    return $out;
}
$blobs = [[60, 40, 0.8, 6], [100, 200, 0.7, 8], [80, 300, 0.6, 5], [130, 120, 0.5, 7]];
$ref = planet($blobs);

$a = PiHistory::align($ref, planet($blobs, 0));
check('the same scan lines up at 0', $a['shift'] === 0 && !$a['mirrored'] && $a['corr'] > 0.99);
$moved = planet($blobs, 73);
$a = PiHistory::align($ref, $moved);
check("a scan from a sky started elsewhere lines up (shift {$a['shift']}, want 287)", abs((($a['shift'] - 287 + 540) % 360) - 180) <= 1 && !$a['mirrored']);
check('and is clearly the one ('.$a['corr'].' vs '.$a['next'].')', $a['corr'] - $a['next'] > 0.3);
$back = PiHistory::shifted($moved, $a['shift'], $a['mirrored']);
check('moved back it matches the newest', PiHistory::align($ref, $back)['shift'] === 0);
$m = planet($blobs, 40, true);
$a = PiHistory::align($ref, $m);
$back = PiHistory::shifted($m, $a['shift'], $a['mirrored']);
check('a mirrored one too (mirrored '.var_export($a['mirrored'], true).')', $a['mirrored'] && PiHistory::align($ref, $back)['shift'] === 0);
$part = planet($blobs, 10, false, 250);
$a = PiHistory::align($ref, $part);
check("a scan seen only partly still lines up (shift {$a['shift']}, want 350)", abs((($a['shift'] - 350 + 540) % 360) - 180) <= 1);

$spots = PiHistory::spots($ref);
check('the hottest spot is found first', $spots !== [] && PiHistory::degreesApart($spots[0]['row'], $spots[0]['col'], 60, 40) < 4);
check('spots are apart', count($spots) >= 3 && PiHistory::degreesApart($spots[0]['row'], $spots[0]['col'], $spots[1]['row'], $spots[1]['col']) >= 12);
// A spot that was worked out cools.
$worked = planet([[60, 40, 0.35, 6], [100, 200, 0.7, 8], [80, 300, 0.6, 5], [130, 120, 0.5, 7]]);
check('a worked-out spot reads cooler', PiHistory::around($worked, 60, 40, 1) < PiHistory::around($ref, 60, 40, 1) - 0.3);

// Heads on the hot spots, in EVE's coordinates (this scan's frame = EVE's, mirrored, shifted 100°).
$eve = planet($blobs, 100, true);
$heads = [];
foreach ([[60, 40], [100, 200], [80, 300], [61, 42], [99, 198], [81, 302], [59, 38]] as [$r, $c]) {
    $heads[] = [($r + 0.5) / 180 * M_PI, ($c + 0.5) / 360 * 2 * M_PI];
}
$t = PiHistory::tie($eve, $heads);
$cell = PiHistory::cellOf($heads[0][0], $heads[0][1], $t);
check("heads tie the scan to EVE (mirrored, z {$t['z']} vs {$t['next_z']})", $t['mirrored'] && $t['z'] > $t['next_z'] + 1 && PiHistory::degreesApart($cell['row'], $cell['col'], 60, (359 - 40 + 100) % 360) < 5);
check('too few heads: no tie', PiHistory::tie($eve, array_slice($heads, 0, 3)) === null);

echo $fails === 0 ? "all ok\n" : "$fails failed\n";
exit($fails === 0 ? 0 : 1);
