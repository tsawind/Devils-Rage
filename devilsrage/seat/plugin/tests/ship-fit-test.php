<?php
declare(strict_types=1);
// Run: php devilsrage/seat/plugin/tests/ship-fit-test.php (plain PHP, no SeAT needed).
require __DIR__.'/../src/Services/ShipFit.php';
use DevilsRage\Seat\Services\ShipFit;

$fails = 0;
function check(string $what, bool $ok): void { global $fails; echo ($ok ? "ok   " : "FAIL ") . $what . "\n"; if (!$ok) $fails++; }

$rows = [(object) ['type_id' => '1', 'location_flag' => 'RigSlot0'], (object) ['type_id' => 2, 'location_flag' => 'MedSlot3'], (object) ['type_id' => 3, 'location_flag' => 'Cargo'], (object) ['type_id' => 4, 'location_flag' => 'DroneBay']];
check('only what is in a slot', ShipFit::fitted($rows) === [['type_id' => 1, 'flag' => 'RigSlot0'], ['type_id' => 2, 'flag' => 'MedSlot3']]);
check('an empty ship', ShipFit::fitted([]) === []);
check('no ship known: no fit, and nothing is looked up', (new ShipFit)->of(1, 2, null) === null);

echo $fails === 0 ? "\nALL PASSED\n" : "\n$fails FAILED\n";
exit($fails === 0 ? 0 : 1);
