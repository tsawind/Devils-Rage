<?php

declare(strict_types=1);

namespace App\Support\Broadcasting;

use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Override;
use Throwable;

/**
 * 1 Jan 2027: when the live-update server is away (it restarts with every deploy), what was being
 * done goes on: it's saved already, only the other open maps hear it later, when they reconnect
 * and load again. Before, the one who did it got an error for something that had worked.
 */
final class SteadyBroadcaster extends PusherBroadcaster
{
    /**
     * @param  array<int, mixed>  $channels
     * @param  string  $event
     * @param  array<string, mixed>  $payload
     */
    #[Override]
    public function broadcast(array $channels, $event, array $payload = []): void
    {
        try {
            parent::broadcast($channels, $event, $payload);
        } catch (BroadcastException $exception) {
            $this->say($exception);
        }
    }

    /** Once a minute is enough. */
    private function say(Throwable $exception): void
    {
        if (Cache::add('broadcast:away', true, 60)) {
            Log::warning('The live-update server is away: '.mb_substr($exception->getMessage(), 0, 160));
        }
    }
}
