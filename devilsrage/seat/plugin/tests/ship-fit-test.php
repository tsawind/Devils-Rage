<?php
declare(strict_types=1);
// Run: php devilsrage/seat/plugin/tests/ship-fit-test.php (plain PHP, no SeAT needed).
require __DIR__.'/../src/Services/ShipFit.php';
use DevilsRage\Seat\Services\ShipFit;

$fails = 0;
function check(string $what, bool $ok): void { global $fails; echo ($ok ? "ok   " : "FAIL ") . $what . "\n"; if (!$ok) $fails++; }

$higgs = ['type_id' => 1, 'flag' => 'RigSlot0'];
$prop = ['type_id' => 2, 'flag' => 'MedSlot0'];
$propElsewhere = ['type_id' => 2, 'flag' => 'MedSlot3'];
check('one ship', ShipFit::sameFit([[$higgs, $prop]]) === [$higgs, $prop]);
check('the same modules in other slots', ShipFit::sameFit([[$higgs, $prop], [$propElsewhere, $higgs]]) !== null);
check('two different fits: not guessed', ShipFit::sameFit([[$higgs, $prop], [$prop]]) === null);
check('two of a module is another fit', ShipFit::sameFit([[$prop], [$prop, $propElsewhere]]) === null);
check('no ship', ShipFit::sameFit([]) === null);

echo $fails === 0 ? "\nALL PASSED\n" : "\n$fails FAILED\n";
exit($fails === 0 ? 0 : 1);
