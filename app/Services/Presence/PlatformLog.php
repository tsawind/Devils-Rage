<?php

declare(strict_types=1);

namespace App\Services\Presence;

use App\Models\PlatformSession;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * 24 Dec (Tsa: "better logs of who is on what platform for how long", admin only): the map's
 * check-ins (every 45 s) add up into sessions per user and platform. A gap of over 3 minutes
 * starts a new session.
 */
final class PlatformLog
{
    public const int GAP_SECONDS = 180;

    public const int KEEP_DAYS = 90;

    public function checkIn(User $user, string $platform, ?string $version, ?string $name = null): void
    {
        $platform = $platform === 'app' ? 'app' : 'browser';
        $version = $version !== null ? mb_substr(mb_trim($version), 0, 40) : null;
        $now = CarbonImmutable::now();
        $open = PlatformSession::query()
            ->where('user_id', $user->id)
            ->where('platform', $platform)
            ->where('last_seen_at', '>=', $now->subSeconds(self::GAP_SECONDS))
            ->latest('last_seen_at')
            ->first();
        if ($open !== null && $open->app_version === $version) {
            $open->forceFill(['last_seen_at' => $now, 'name' => $name ?? $open->name])->save();

            return;
        }
        PlatformSession::query()->create(['user_id' => $user->id, 'name' => $name, 'platform' => $platform, 'app_version' => $version, 'started_at' => $now, 'last_seen_at' => $now]);
    }

    /**
     * Per user: online now (and on what), time on each platform today and in the last 7 days,
     * the last app version, last seen. Plus the latest sessions.
     *
     * @return array{people: list<array<string, mixed>>, sessions: list<array<string, mixed>>}
     */
    public function summary(): array
    {
        $now = CarbonImmutable::now();
        PlatformSession::query()->where('last_seen_at', '<', $now->subDays(self::KEEP_DAYS))->delete();
        $since = $now->subDays(7);
        $rows = PlatformSession::query()->where('last_seen_at', '>=', $since)->orderBy('started_at')->get();
        $today = $now->startOfDay();
        $people = [];
        foreach ($rows as $s) {
            $id = $s->user_id;
            $people[$id] ??= ['name' => 'User '.$id, 'online' => [], 'today' => ['app' => 0, 'browser' => 0], 'week' => ['app' => 0, 'browser' => 0], 'version' => null, 'last_seen' => null];
            if ($s->name !== null) {
                $people[$id]['name'] = $s->name;
            }
            $start = $s->started_at->max($since);
            $secs = max(0, $s->last_seen_at->getTimestamp() - $start->getTimestamp());
            $people[$id]['week'][$s->platform] += $secs;
            if ($s->last_seen_at->gte($today)) {
                $people[$id]['today'][$s->platform] += max(0, $s->last_seen_at->getTimestamp() - $s->started_at->max($today)->getTimestamp());
            }
            if ($s->last_seen_at->gte($now->subSeconds(self::GAP_SECONDS)) && ! in_array($s->platform, $people[$id]['online'], true)) {
                $people[$id]['online'][] = $s->platform;
            }
            if ($s->platform === 'app' && $s->app_version !== null) {
                $people[$id]['version'] = $s->app_version;
            }
            $people[$id]['last_seen'] = max($people[$id]['last_seen'] ?? '', $s->last_seen_at->toIso8601String());
        }
        $people = array_values($people);
        usort($people, fn (array $a, array $b): int => [count($b['online']), $b['week']['app'] + $b['week']['browser']] <=> [count($a['online']), $a['week']['app'] + $a['week']['browser']]);
        $sessions = $rows->sortByDesc('last_seen_at')->take(40)->map(fn (PlatformSession $s): array => [
            'name' => $s->name ?? ('User '.$s->user_id),
            'platform' => $s->platform,
            'version' => $s->app_version,
            'started_at' => $s->started_at->toIso8601String(),
            'secs' => max(0, $s->last_seen_at->getTimestamp() - $s->started_at->getTimestamp()),
            'online' => $s->last_seen_at->gte($now->subSeconds(self::GAP_SECONDS)),
        ])->values()->all();

        return ['people' => $people, 'sessions' => $sessions];
    }
}
