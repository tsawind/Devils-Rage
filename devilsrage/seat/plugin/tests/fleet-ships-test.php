<?php
declare(strict_types=1);
// Run: php devilsrage/seat/plugin/tests/fleet-ships-test.php (plain PHP, no SeAT needed).
require __DIR__.'/../src/Skills/FleetShips.php';
use DevilsRage\Seat\Skills\FleetShips;

$fails = 0;
function check(string $what, bool $ok): void { global $fails; echo ($ok ? "ok   " : "FAIL ") . $what . "\n"; if (!$ok) $fails++; }

$lines = FleetShips::read(['7', '', '7', '', '9'], ['3', '2', '1', '5', '0'], [1 => 'Claymore', 3 => ' ']);
check('the same fit twice is one line, an empty line and a zero go', $lines === [['fit' => 7, 'hull' => null, 'count' => 4], ['fit' => 0, 'hull' => 'Claymore', 'count' => 2]]);
check('a picked fit replaces the hull it was waiting for', FleetShips::read(['5'], ['1'], ['Vargur']) === [['fit' => 5, 'hull' => null, 'count' => 1]]);
check('never more ships than the limit', array_sum(array_column(FleetShips::read(['1', '2'], ['50', '50']), 'count')) === FleetShips::MAX_SHIPS);
$people = FleetShips::byPerson(['a' => [1, 2], 'b' => [3], 'c' => [4], 'd' => [5]], ['a' => 'Tsa', 'b' => 'Tsa', 'c' => 'Man', 'd' => 'Man'], [1 => 900000, 2 => 0, 3 => 3600, 4 => 9999999], 604800);
check('one pilot per account, the one that needs least', $people === ['Tsa' => ['ready' => 1, 'soon' => 1, 'later' => 0], 'Man' => ['ready' => 0, 'soon' => 0, 'later' => 1]]);
check('the skill most pilots lack comes first', array_key_first(FleetShips::common([[10 => 5, 11 => 1], [11 => 4], []])) === 11 && FleetShips::common([[11 => 1], [11 => 4]])[11] === ['pilots' => 2, 'level' => 4]);

echo $fails === 0 ? "\nALL PASSED\n" : "\n$fails FAILED\n";
exit($fails === 0 ? 0 : 1);
