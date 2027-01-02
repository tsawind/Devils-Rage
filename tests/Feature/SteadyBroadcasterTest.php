<?php

declare(strict_types=1);

use App\Events\Maps\MapResyncEvent;
use App\Support\Broadcasting\SteadyBroadcaster;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Log;

it('goes on when the live-update server is away', function () {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'key',
        'broadcasting.connections.reverb.secret' => 'secret',
        'broadcasting.connections.reverb.app_id' => 'app',
        // Nobody listens there.
        'broadcasting.connections.reverb.options' => ['host' => '127.0.0.1', 'port' => 9, 'scheme' => 'http', 'useTLS' => false],
    ]);
    Log::shouldReceive('warning')->once()->withArgs(fn (string $text): bool => str_contains($text, 'live-update server is away'));

    expect(Broadcast::connection('reverb'))->toBeInstanceOf(SteadyBroadcaster::class);
    broadcast(new MapResyncEvent(1));
    broadcast(new MapResyncEvent(1));
});
