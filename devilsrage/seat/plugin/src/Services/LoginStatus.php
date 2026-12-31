<?php

declare(strict_types=1);

namespace DevilsRage\Seat\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Seat\Eveapi\Models\RefreshToken;
use Throwable;

/**
 * Patch 49: for My accounts, whether each character's logins work: in SeAT (its login is there,
 * not expired, with every permission SeAT asks for) and in the mapper (asked over the bot key).
 */
final class LoginStatus
{
    public const OK = 'ok';
    public const EXPIRED = 'expired';
    public const SCOPES = 'scopes';
    public const MISSING = 'missing';
    /** Patch 49b: logged in on purpose with public data only. Counts as fine. */
    public const PUBLIC = 'public';

    /** @var list<int> Patch 54: characters the desktop app saw with EVE's "Log Chat to File" off (from the last mapper() answer). */
    private array $chatLogOff = [];

    /** @var list<int> */
    private array $known = [];

    /**
     * SeAT login state per character id: ok, expired (log in again), scopes (permissions missing:
     * log in again to add them) or missing (never logged in to SeAT).
     *
     * @param  list<int>  $characterIds
     * @param  list<int>  $publicOnly  characters the pilot logged in with public data only
     * @param  array<int, list<string>>  $chosen  Patch 74: the permissions an ally / partial character chose (instead of all)
     * @return array<int, string>
     */
    public function seat(array $characterIds, array $publicOnly = [], array $chosen = []): array
    {
        $tokens = RefreshToken::withTrashed()
            ->whereIn('character_id', $characterIds)
            ->get()
            ->keyBy(fn (RefreshToken $token): int => (int) $token->character_id);
        $required = $this->requiredScopes();

        $status = [];
        foreach ($characterIds as $id) {
            $token = $tokens->get($id);
            if ($token === null) {
                $status[$id] = self::MISSING;
            } elseif ($token->trashed()) {
                $status[$id] = self::EXPIRED;
            } elseif (in_array($id, $publicOnly, true)) {
                $status[$id] = self::PUBLIC;
            } elseif (array_diff(isset($chosen[$id]) ? array_values(array_diff($chosen[$id], ['publicData'])) : $required, (array) $token->scopes) !== []) {
                $status[$id] = self::SCOPES;
            } else {
                $status[$id] = self::OK;
            }
        }

        return $status;
    }

    /**
     * Whether the mapper has a working login per character id; null when the mapper couldn't
     * be asked (not set up, or down).
     *
     * @param  list<int>  $characterIds
     * @param  list<int>  $publicOnly  for these, any mapper login counts (no tracking wanted)
     * @param  array<int, list<string>>  $allies  30 Dec: what these share (AccessScopes groups): their
     *                                            mapper login needs those permissions only
     * @return array<int, bool>|null
     */
    public function mapper(array $characterIds, array $publicOnly = [], array $allies = []): ?array
    {
        $key = (string) config('devilsrage.bot_api_key', '');
        $url = rtrim((string) config('devilsrage.mapper_url', ''), '/');
        if ($characterIds === [] || strlen($key) < 32 || $url === '') {
            return null;
        }

        try {
            $response = Http::timeout(4)
                ->acceptJson()
                ->withHeaders(['X-DR-Key' => $key, 'User-Agent' => "Devil's Rage SeAT plugin"])
                ->get($url.'/seat-api/characters', ['ids' => implode(',', $characterIds)]);
            if (! $response->successful()) {
                Log::warning('devilsrage: the mapper answered '.$response->status().' about logins');

                return null;
            }
            $answer = (array) $response->json('characters', []);
            $known = (array) $response->json('known', []);
            $missing = (array) $response->json('missing', []);
            $this->known = array_map('intval', array_keys(array_filter($known)));
            $this->chatLogOff = array_values(array_map('intval', (array) $response->json('chat_log_off', [])));
        } catch (Throwable $e) {
            Log::warning('devilsrage: could not ask the mapper about logins: '.$e->getMessage());

            return null;
        }

        $status = [];
        foreach ($characterIds as $id) {
            $status[$id] = in_array($id, $publicOnly, true)
                ? (bool) ($known[(string) $id] ?? $answer[(string) $id] ?? false)
                : (bool) ($answer[(string) $id] ?? false);
            if (! $status[$id] && isset($allies[$id]) && array_key_exists((string) $id, $missing)) {
                $status[$id] = array_filter((array) $missing[(string) $id], fn (string $scope): bool => in_array(AccessScopes::groupOf($scope), $allies[$id], true)) === [];
            }
        }

        return $status;
    }

    /**
     * 30 Dec: of the characters last asked about with mapper(), the ones that ever logged in there.
     *
     * @return list<int>
     */
    public function known(): array
    {
        return $this->known;
    }

    /**
     * 30 Dec: a character set to Public shares nothing with the mapper either: its logins there go.
     */
    public function forgetInMapper(int $characterId): void
    {
        $key = (string) config('devilsrage.bot_api_key', '');
        $url = rtrim((string) config('devilsrage.mapper_url', ''), '/');
        if (strlen($key) < 32 || $url === '') {
            return;
        }
        try {
            Http::timeout(4)->acceptJson()->withHeaders(['X-DR-Key' => $key, 'User-Agent' => "Devil's Rage SeAT plugin"])
                ->post($url.'/seat-api/forget-character', ['character' => $characterId]);
        } catch (Throwable $e) {
            Log::warning('devilsrage: the mapper did not drop a public character: '.$e->getMessage());
        }
    }

    /**
     * Patch 54: of the characters last asked about with mapper(), the ones the desktop app saw
     * with EVE's "Log Chat to File" off.
     *
     * @return list<int>
     */
    public function chatLogOff(): array
    {
        return $this->chatLogOff;
    }

    /**
     * The permissions SeAT asks for (its default SSO scope profile), without publicData.
     *
     * @return list<string>
     */
    public function requiredScopes(): array
    {
        try {
            $profiles = collect(setting('sso_scopes', true));
        } catch (Throwable) {
            return [];
        }
        $default = $profiles->first(fn ($profile): bool => (bool) ($profile->default ?? false)) ?? $profiles->first();

        return array_values(array_diff((array) ($default->scopes ?? []), ['publicData']));
    }
}
