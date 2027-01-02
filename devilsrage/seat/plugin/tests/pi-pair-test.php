<?php
declare(strict_types=1);
// Run: php devilsrage/seat/plugin/tests/pi-pair-test.php (plain PHP, no SeAT needed).
foreach (['PiScan', 'PiPlanner', 'PiTemplate', 'PiLayout', 'PiRoutes', 'PiPair'] as $class) {
    require __DIR__.'/../src/Pi/'.$class.'.php';
}
use DevilsRage\Seat\Pi\PiLayout;
use DevilsRage\Seat\Pi\PiPair;
use DevilsRage\Seat\Pi\PiScan;
use DevilsRage\Seat\Pi\PiTemplate;

$fails = 0;
function check(string $what, bool $ok): void { global $fails; echo ($ok ? "ok   " : "FAIL ") . $what . "\n"; if (!$ok) $fails++; }

// Two planets' worth of ground with hot blobs planted on them.
$flat = str_repeat(chr(PiScan::encodeHeat(0.2)), PiScan::GRID_W * PiScan::GRID_H);
$blob = function (string $m, int $row, int $col, float $heat, int $size = 8): string {
    for ($r = $row - $size; $r <= $row + $size; $r++) { for ($c = $col - $size; $c <= $col + $size; $c++) { $m[$r * PiScan::GRID_W + ($c + PiScan::GRID_W) % PiScan::GRID_W] = chr(PiScan::encodeHeat($heat)); } }
    return $m;
};
$la = fn (int $row): float => ($row + 0.5) / 180 * M_PI;
$lo = fn (int $col): float => ($col + 0.5) / 360 * 2 * M_PI;

$map = $blob($blob($flat, 60, 2, 0.9), 120, 250, 0.8);
$t = microtime(true);
$smooth = PiPair::smooth($map, 0.08);
$ms = (microtime(true) - $t) * 1000;
echo '     smoothed in '.round($ms)." ms\n";
check('the mean round a spot is the slow way\'s mean', (function () use ($smooth, $map, $la, $lo) {
    foreach ([[60, 2], [60, 359], [55, 10], [120, 245], [20, 100], [90, 180]] as [$r, $c]) {
        $slow = PiScan::meanAround($map, $la($r), $lo($c), 0.08)['heat'];
        if (abs($slow - $smooth[$r * 360 + $c]) > 0.02) { echo "     $r,$c: $slow vs {$smooth[$r * 360 + $c]}\n"; return false; }
    }
    return true;
})());
$spots = PiPair::spots($map, 0.03);
check('the hottest spot first, over longitude 0 too', abs($spots[0]['lat'] - $la(60)) < 0.06 && (abs($spots[0]['lon'] - $lo(2)) < 0.08 || $spots[0]['lon'] > 6.2) && $spots[0]['heat'] > 0.85);
check('spots stand apart', (function () use ($spots) { foreach ($spots as $i => $a) { foreach ($spots as $j => $b) { if ($i < $j && PiLayout::distance($a['lat'], $a['lon'], $b['lat'], $b['lon']) < 0.0899) return false; } } return true; })());
$free = PiPair::spots($map, 0.03, [[$la(60), $lo(2)]]);
check('not on a corp mate\'s ground', abs($free[0]['lat'] - $la(120)) < 0.1);
$half = substr($map, 0, 360 * 90).str_repeat(chr(0), 360 * 90);
check('nothing where the scan hasn\'t looked', max(array_column(PiPair::spots($half, 0.03, [], 400), 'lat')) < M_PI / 2);

// A scanner that counts the other way and started 70° round: the corp's heads show how it lies.
$turned = PiPair::inEve(PiPair::inEve($map, ['shift' => 0, 'mirrored' => false]), ['shift' => 0, 'mirrored' => false]);
check('turning by nothing changes nothing', $turned === $map);
$scanned = str_repeat(chr(0), strlen($map));
for ($r = 0; $r < 180; $r++) { for ($c = 0; $c < 360; $c++) { $scanned[$r * 360 + (359 - $c + 70) % 360] = $map[$r * 360 + $c]; } }
$heads = [];
foreach ([[60, 2], [120, 250]] as [$r, $c]) { foreach ([[-3, -3], [-3, 3], [3, -3], [3, 3], [0, 0], [6, 0], [0, 7]] as [$dr, $dc]) { $heads[] = [$la($r + $dr), $lo(($c + $dc + 360) % 360)]; } }
$tie = PiPair::tie([[$scanned, $heads]]);
check('the corp\'s heads tie a scan to EVE\'s map', $tie !== null && $tie['mirrored'] && abs($tie['shift'] - 70) <= 2 && $tie['z'] - $tie['next_z'] >= 1.5);
$back = PiPair::inEve($scanned, ['shift' => 70, 'mirrored' => true]);
check('and it reads right on it', $back === $map);

// The pair: A's best is far from B's only good one; A's second is near it.
$a = $blob($blob($flat, 90, 20, 1.0), 90, 200, 0.85);
$b = $blob($flat, 90, 220, 0.85);
$pair = PiPair::best(PiPair::spots($a, 0.03), PiPair::spots($b, 0.03), 5000);
check('a pair one setup can reach, judged by its weaker line', $pair !== null && abs($pair['a']['lon'] - $lo(200)) < 0.12 && abs($pair['b']['lon'] - $lo(220)) < 0.12 && $pair['heads'] === [6, 6]);
echo '     '.round($pair['km']).' km apart, score '.round($pair['score'], 2)."\n";

check('all 12 heads to about 2,400 km, 11 to about 6,000, 10 beyond', PiPair::heads(2300, true) === [6, 6] && PiPair::heads(2600, true) === [5, 6] && PiPair::heads(2600, false) === [6, 5] && PiPair::heads(7000, true) === [5, 5] && PiPair::heads(12000, true) === null);

$types = ['ecu' => 2848, 'launchpad' => 2544, 'storage' => 2541, 'basic' => 2473, 'advanced' => 2474];
$names = [2016 => ['name' => 'Planet (Barren)', 'tier' => 0], 2848 => ['name' => 'Barren Extractor Control Unit', 'tier' => 0], 2544 => ['name' => 'Barren Launchpad', 'tier' => 0], 2541 => ['name' => 'Barren Storage Facility', 'tier' => 0],
    2473 => ['name' => 'Barren Basic Industry Facility', 'tier' => 0], 2474 => ['name' => 'Barren Advanced Industry Facility', 'tier' => 0], 2267 => ['name' => 'Base Metals', 'tier' => 0], 2270 => ['name' => 'Noble Metals', 'tier' => 0], 2398 => ['name' => 'Reactive Metals', 'tier' => 1], 2399 => ['name' => 'Precious Metals', 'tier' => 1], 3689 => ['name' => 'Mechanical Parts', 'tier' => 2]];
foreach ([[5000, 0.35], [2820, 0.03], [2820, 0.05], [15850, 0.14]] as [$radius, $apart]) {
    $at = fn (float $x) => ['lat' => 1.3, 'lon' => $x];
    $made = PiPair::layout(['planet_type_id' => 2016, 'radius_km' => $radius, 'a' => $at(3.0), 'b' => $at(3.0 + $apart), 'heads' => [6, 6], 'types' => $types, 'p0' => [2267, 2270], 'p1' => [2398, 2399], 'p2' => 3689]);
    $tag = round(PiLayout::distance(1.3, 3.0, 1.3, 3.0 + $apart) * $radius).' km on '.$radius.' km: ';
    $parsed = PiTemplate::parse(json_encode($made['template'], JSON_PRESERVE_ZERO_FRACTION));
    $sum = PiTemplate::summary($parsed, $names);
    check($tag.'makes the P2 with the standard setup', $sum['makes'] === ['Mechanical Parts'] && $sum['factories'] === ['basic' => 4, 'advanced' => 2, 'hightech' => 0] && $sum['storage'] === ['launchpad' => 1, 'storage' => 2] && $sum['links'] === 10);
    check($tag.'any-input routes, none missing', $sum['routes']['missing'] === 0 && $sum['routes']['wanted'] === 24);
    check($tag.'fits a command center 5 ('.round($made['power']).' MW)', $made['power'] <= 19000 && $made['cpu'] <= 25415);
    $closest = INF;
    $pins = $made['template']['P'];
    foreach ($pins as $i => $p) { foreach ($pins as $j => $q) { if ($i < $j) { $closest = min($closest, PiLayout::distance($p['La'], $p['Lo'], $q['La'], $q['Lo']) * $radius); } } }
    check($tag.'buildings at least 28 km apart ('.round($closest, 1).')', $closest >= 28);
    $linked = [];
    foreach ($made['template']['L'] as $l) { $linked[$l['S'].'-'.$l['D']] = $linked[$l['D'].'-'.$l['S']] = true; }
    check($tag.'every route runs along links', (function () use ($made, $linked) { foreach ($made['template']['R'] as $r) { for ($i = 1; $i < count($r['P']); $i++) { if (! isset($linked[$r['P'][$i - 1].'-'.$r['P'][$i]])) return false; } } return true; })());
    check($tag.'extractors on their spots', abs($pins[3]['Lo'] - 3.0) < 1e-4 && abs($pins[4]['Lo'] - 3.0 - $apart) < 1e-4 && $pins[3]['S'] === 2267 && $pins[4]['S'] === 2270);
}
echo $fails ? "\n$fails failed\n" : "\nall passed\n";
exit($fails ? 1 : 0);
