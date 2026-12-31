<?php

declare(strict_types=1);

namespace App\Jobs\Characters;

use App\Actions\MapConnections\BroadcastMapConnectionAction;
use App\Actions\MapConnections\InferMassStatusFromJumpsAction;
use App\Models\CharacterStatus;
use App\Models\MapConnection;
use App\Models\MapConnectionJump;
use App\Support\JumpMass;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use NicolasKion\Esi\Esi;
use Throwable;

/**
 * 31 Dec (Tsa: "Something isn't tracking right": Naglfars logged through a 375M hole): the desktop
 * app sees a jump at once, and it was logged with the ship EVE last told us about, which can be
 * from before the pilot changed ships or logged in. A few seconds later EVE is asked, and the
 * jump gets the ship it really was.
 */
final class SettleJumpShip implements ShouldQueue
{
    use Queueable;

    /** EVE's ship answer is up to 5 s old: by then it's from after the jump. */
    public const int WAIT_SECONDS = 8;

    /** Older than this, the pilot may be in another ship again. */
    private const int TOO_OLD_SECONDS = 90;

    /** @param  bool  $keepMass  a mass plan said what this jump weighs */
    public function __construct(public int $jumpId, public bool $keepMass = false) {}

    public function handle(Esi $esi, InferMassStatusFromJumpsAction $inferMassStatus, BroadcastMapConnectionAction $broadcast): void
    {
        $jump = MapConnectionJump::query()->with('map')->find($this->jumpId);
        if (! $jump instanceof MapConnectionJump || $jump->character_id === null || $jump->getAttribute('edited_by_name') !== null || $jump->created_at->lt(now()->subSeconds(self::TOO_OLD_SECONDS))) {
            return;
        }
        $status = CharacterStatus::query()->where('character_id', $jump->character_id)->first();
        if (! $status instanceof CharacterStatus) {
            return;
        }
        try {
            $answer = $esi->getShip($status->character);
        } catch (Throwable) {
            return;
        }
        if ($answer->failed()) {
            return;
        }
        $ship = $answer->data;
        if ($status->ship_type_id !== $ship->ship_type_id || $status->ship_item_id !== $ship->ship_item_id || $status->ship_name !== $ship->ship_name) {
            $status->update(['ship_type_id' => $ship->ship_type_id, 'ship_item_id' => $ship->ship_item_id, 'ship_name' => $ship->ship_name]);
            DispatchCharacterStatusEvents::broadcastFor([$status->character_id]);
        }
        if ($jump->ship_type_id === $ship->ship_type_id) {
            return;
        }
        $jump->update([
            'ship_type_id' => $ship->ship_type_id,
            'ship_name' => $ship->ship_name,
            // EVE says this is the ship: it counts, also when it's too big for the type someone
            // gave the hole (then the type is what's wrong).
            ...($this->keepMass ? [] : ['mass' => JumpMass::of($jump->map, $jump->character_id, $ship->ship_type_id, $ship->ship_item_id)['mass']]),
        ]);
        $connection = $jump->map_connection_id === null ? null : MapConnection::query()->find($jump->map_connection_id);
        if ($connection instanceof MapConnection) {
            $inferMassStatus->afterCorrection($connection);
            $broadcast->handle($connection);
        }
    }
}
