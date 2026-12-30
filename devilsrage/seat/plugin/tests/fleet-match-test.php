<?php
declare(strict_types=1);
// Run: php devilsrage/seat/plugin/tests/fleet-match-test.php (plain PHP, no SeAT needed).
require __DIR__.'/../src/Skills/FleetMatch.php';
use DevilsRage\Seat\Skills\FleetMatch;

$fails = 0;
function check(string $what, bool $ok): void { global $fails; echo ($ok ? "ok   " : "FAIL ") . $what . "\n"; if (!$ok) $fails++; }

// Account a flies both; b only the Vargur; first come first served would leave b with the Claymore.
$out = FleetMatch::assign(['vargur', 'claymore'], ['a' => [1, 2], 'b' => [3]], ['vargur' => [1 => 0, 2 => 9, 3 => 0], 'claymore' => [1 => 5, 2 => 0, 3 => 900]]);
check('the account that can do both takes the rarer seat', $out[0]['account'] === 'b' && $out[1]['account'] === 'a');
check('with the character that needs least', $out[1]['character_id'] === 2 && $out[1]['missing'] === 0.0);

$out = FleetMatch::assign(['x', 'x', 'x'], ['a' => [1], 'b' => [2]], ['x' => [1 => 10, 2 => 20]]);
check('more seats than accounts: one stays empty', count(array_filter($out, fn ($s) => $s['account'] === null)) === 1 && count($out) === 3);
check('never two seats for one account', count(array_unique(array_filter(array_column($out, 'account')))) === 2);
$out = FleetMatch::assign(['x'], ['a' => [1], 'b' => [2], '7' => [3]], ['x' => [1 => 10, 2 => 20, 3 => 1]]);
check('more accounts than seats: the best one', $out[0]['account'] === '7');
check('nobody at all', FleetMatch::assign(['x'], [], ['x' => []])[0]['account'] === null && FleetMatch::assign([], ['a' => [1]], []) === []);

// Against every possible way, for small random fleets.
mt_srand(7);
$permutations = function (array $items) use (&$permutations): array { if (count($items) < 2) return [$items]; $all = []; foreach ($items as $i => $item) { $rest = $items; unset($rest[$i]); foreach ($permutations(array_values($rest)) as $p) $all[] = [$item, ...$p]; } return $all; };
$same = true;
for ($round = 0; $round < 60; $round++) {
    $seats = ['s0', 's1', 's2', 's3', 's4']; $accounts = []; $missing = [];
    foreach (range(0, 4) as $a) { $accounts["acc$a"] = [$a]; foreach ($seats as $s) $missing[$s][$a] = mt_rand(0, 50); }
    $got = array_sum(array_column(FleetMatch::assign($seats, $accounts, $missing), 'missing'));
    $least = min(array_map(fn ($p) => array_sum(array_map(fn ($s, $a) => $missing[$s][$a], $seats, $p)), $permutations([0, 1, 2, 3, 4])));
    $same = $same && (int) $got === $least;
}
check('always the cheapest of all ways (60 random fleets)', $same);

$start = microtime(true);
$accounts = []; $missing = [];
foreach (range(1, 40) as $a) { $accounts["a$a"] = [$a * 3, $a * 3 + 1, $a * 3 + 2]; foreach ($accounts["a$a"] as $c) $missing['x'][$c] = mt_rand(0, 5_000_000); }
FleetMatch::assign(array_fill(0, 30, 'x'), $accounts, $missing);
check('30 ships, 40 accounts in under half a second', microtime(true) - $start < 0.5);

check('a ship with all of its fit', FleetMatch::fitted([10 => 3, 11 => 1], [10 => 3, 11 => 1, 99 => 5]) === 100);
check('half of it', FleetMatch::fitted([10 => 3, 11 => 1], [10 => 2]) === 50);

echo $fails === 0 ? "\nALL PASSED\n" : "\n$fails FAILED\n";
exit($fails === 0 ? 0 : 1);
