<?php
declare(strict_types=1);
// Run: php devilsrage/seat/plugin/tests/app-files-test.php (plain PHP, no SeAT needed).
namespace Illuminate\Database\Eloquent { if (!class_exists(Model::class)) { abstract class Model {} } }
namespace {
require __DIR__.'/../src/Models/AppFile.php';
use DevilsRage\Seat\Models\AppFile;

$fails = 0;
function check(string $what, bool $ok): void { global $fails; echo ($ok ? "ok   " : "FAIL ") . $what . "\n"; if (!$ok) $fails++; }

check('a plain name is fine', AppFile::nameOk('Devils Rage save 2026-12-08 01-30.zip'));
check('slashes and colons are not', !AppFile::nameOk('../x.zip') && !AppFile::nameOk('C:x') && !AppFile::nameOk('a\\b'));
check('empty is not', !AppFile::nameOk(''));
check('a 30 MB save fits an empty space', AppFile::fits(0, 30 * 1024 * 1024));
check('nothing past the quota', !AppFile::fits(AppFile::QUOTA - 10, 11));
check('no empty files, none over the file limit', !AppFile::fits(0, 0) && !AppFile::fits(0, AppFile::MAX_FILE + 1));
check('pieces stay under PHP\'s 8 MB post limit', AppFile::CHUNK < 8 * 1024 * 1024);

echo $fails === 0 ? "\nALL PASSED\n" : "\n$fails FAILED\n";
exit($fails === 0 ? 0 : 1);
}
