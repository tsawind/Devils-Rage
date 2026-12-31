<?php
declare(strict_types=1);
// Run: php devilsrage/seat/plugin/tests/mapper-step-test.php (plain PHP, no SeAT needed).
namespace {
    function config(string $key, mixed $default = null): mixed { return $key === 'devilsrage.mapper_url' ? 'https://mapper.test/' : $default; }
    function route(string $name, array $q = []): string { return 'https://seat.test/your-accounts?'.http_build_query($q); }
}
namespace DevilsRage\Seat\Services {
    final class LoginStatus
    {
        public function __construct(private ?array $answer, private array $known = []) {}
        public array $asked = [];
        public function mapper(array $ids, array $public = [], array $allies = []): ?array { $this->asked = [$ids, $public, $allies]; return $this->answer; }
        public function known(): array { return $this->known; }
    }
    require __DIR__.'/../src/Services/MapperStep.php';
    $fails = 0;
    $check = function (string $what, bool $ok) use (&$fails): void { echo ($ok ? 'ok   ' : 'FAIL ').$what."\n"; if (! $ok) { $fails++; } };
    $query = function (?string $url): array { parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $q); return $q; };

    $check('already in the mapper: nothing to do', (new MapperStep(new LoginStatus([5 => true], [5])))->after(5, null, []) === null);
    $check('the mapper is down: SeAT only', (new MapperStep(new LoginStatus(null)))->after(5, null, []) === null);
    $check('an ally that keeps its location to itself needs no mapper', (new MapperStep(new LoginStatus([5 => false])))->after(5, ['skills'], []) === null);
    $new = (new MapperStep(new LoginStatus([5 => false])))->after(5, null, []);
    $check('a new pilot goes on to the mapper', str_starts_with((string) $new, 'https://mapper.test/characters/add-from-seat?') && $query($new) === ['return' => 'https://seat.test/your-accounts?done=1', 'character' => '5']);
    $logins = new LoginStatus([5 => false, 6 => true], [6]);
    $ally = (new MapperStep($logins))->after(5, ['location', 'skills'], [6]);
    $check('an ally asks for its own share only', ($query($ally)['share'] ?? '') === 'location,skills' && ($query($ally)['known'] ?? '') === '1');
    $check('asked about all of the pilot\'s characters', $logins->asked === [[5, 6], [], [5 => ['location', 'skills']]]);
    echo $fails === 0 ? "\nALL PASSED\n" : "\n$fails FAILED\n";
    exit($fails === 0 ? 0 : 1);
}
