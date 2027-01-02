<?php

declare(strict_types=1);

namespace App\Actions\Tracking;

use App\Actions\MapConnections\RecordMapConnectionJumpAction;
use App\Jobs\Characters\DispatchCharacterStatusEvents;
use App\Models\Character;
use App\Models\CharacterStatus;
use App\Models\Solarsystem;
use App\Support\LocationTiming;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Patch 46: the desktop app read "Channel changed to Local : <system>" from EVE's chat log.
 * The character is there now: move it on the map straight away (the same way an ESI answer
 * does), without waiting for the next location poll.
 *
 * Patch 54 (fast mode): everyone's map hears about it at once, instead of with the next ESI
 * location round (every 5 s, and only once ESI has answered for every online character, so
 * slow or down ESI held app jumps back too). The character counts as online: it's jumping.
 * ESI keeps polling and recording as before.
 */
final readonly class ReportAppLocationAction
{
    /** How long an app report outranks ESI answers that still show the old system. */
    public const int TRUSTED_FOR_SECONDS = 20;

    public function __construct(private RecordMapConnectionJumpAction $recordJumpAction) {}

    /**
     * @return bool whether the character moved
     */
    public function handle(Character $character, Solarsystem $solarsystem): bool
    {
        $status = CharacterStatus::query()->where('character_id', $character->id)->first();

        if ($status === null) {
            return false;
        }

        $previous_solarsystem_id = $status->solarsystem_id;

        if ($previous_solarsystem_id === $solarsystem->id) {
            $status->update(['app_location_at' => now()]);

            return false;
        }

        CloneWakeAction::moving($status, $solarsystem->id);
        $status->update([
            'solarsystem_id' => $solarsystem->id,
            'station_id' => null,
            'structure_id' => null,
            'app_location_at' => now(),
            'is_online' => true,
            'last_online_at' => now(),
        ]);

        try {
            // A pilot's first place ever is no jump.
            if ($previous_solarsystem_id !== null) {
                $this->recordJumpAction->handle(
                    $character->id,
                    $previous_solarsystem_id,
                    $solarsystem->id,
                    $status->ship_type_id,
                    $status->ship_name,
                );
            }
        } catch (Throwable $exception) {
            Log::warning(sprintf('Failed to record app-reported jump for character %d', $character->id), [
                'exception' => $exception,
            ]);
        }

        DispatchCharacterStatusEvents::broadcastFor([$character->id]);
        LocationTiming::appMoved($character->id);

        return true;
    }
}
