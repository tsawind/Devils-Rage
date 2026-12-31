<?php

declare(strict_types=1);

namespace App\Actions\Tracking;

use App\Actions\MapConnections\BroadcastMapConnectionAction;
use App\Actions\MapSolarsystem\HideMapSolarsystemsAction;
use App\Jobs\Characters\DispatchCharacterStatusEvents;
use App\Models\Character;
use App\Models\CharacterStatus;
use App\Models\Map;
use App\Models\MapConnection;
use App\Models\MapConnectionJump;
use App\Models\MapSolarsystem;
use App\Models\Signature;
use App\Support\Broadcasting\MapBroadcaster;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 30 Dec (Tsa self-destructed in Daisy and the map drew a hole to his home station's system): a
 * pilot who died, or clone jumped, wakes up docked and in another ship. Nobody comes out of a
 * wormhole like that. So what the map made of that "jump" comes off again.
 *
 * The move itself is known first (the desktop app's chat log, or ESI's location); the first ESI
 * answer from the new system then decides: in space means a real jump, docked in another ship
 * means a clone.
 */
final readonly class CloneWakeAction
{
    /** How long after a move ESI may still tell the two apart; later the pilot may simply have docked. */
    private const int WINDOW_SECONDS = 45;

    /** How long the map says it, and refuses to draw that jump. */
    private const int TOLD_FOR_SECONDS = 120;

    public function __construct(
        private MapBroadcaster $mapBroadcaster,
        private HideMapSolarsystemsAction $hideMapSolarsystemsAction,
        private BroadcastMapConnectionAction $broadcastMapConnection,
    ) {}

    /**
     * The character is about to be moved to another system: remember what it left in, and which maps
     * had the new system already.
     */
    public static function moving(CharacterStatus $status, int $toSolarsystemId): void
    {
        Cache::forget(self::wokeKey($status->character_id));
        if ($status->getAttribute('solarsystem_id') === null || $status->getAttribute('ship_item_id') === null) {
            Cache::forget(self::arrivalKey($status->character_id));

            return;
        }

        Cache::put(self::arrivalKey($status->character_id), [
            'from' => $status->solarsystem_id,
            'to' => $toSolarsystemId,
            'ship_item_id' => $status->ship_item_id,
            'was_docked' => self::isDocked($status->getAttribute('station_id'), $status->getAttribute('structure_id')),
            'at' => now()->getTimestamp(),
            'on_map' => MapSolarsystem::query()->where('solarsystem_id', $toSolarsystemId)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(),
        ], self::WINDOW_SECONDS);
    }

    /**
     * An ESI location from the new system, before its ship is known. Returns true when the ship
     * decides it (docked): worth asking for now. In space it was a real jump.
     */
    public static function undecided(int $characterId, int $solarsystemId, ?int $stationId, ?int $structureId): bool
    {
        $arrival = self::arrival($characterId);
        if ($arrival === null || $arrival['to'] !== $solarsystemId) {
            return false;
        }
        if (self::isDocked($stationId, $structureId)) {
            return true;
        }
        Cache::forget(self::arrivalKey($characterId));

        return false;
    }

    /**
     * For the character's owner and the map: it woke up in a clone moments ago.
     *
     * @return array{from_solarsystem_id: int, to_solarsystem_id: int, died: bool, at: string}|null
     */
    public static function woke(int $characterId): ?array
    {
        /** @var array{from_solarsystem_id: int, to_solarsystem_id: int, died: bool, at: string}|null $woke */
        $woke = Cache::get(self::wokeKey($characterId));

        return $woke;
    }

    /**
     * The page may ask to draw the jump only after it was found out: is it one of this pilot's
     * characters that woke up there?
     */
    public static function explains(?int $userId, int $fromMapSolarsystemId, int $toSolarsystemId): bool
    {
        if ($userId === null) {
            return false;
        }
        $from = MapSolarsystem::query()->whereKey($fromMapSolarsystemId)->value('solarsystem_id');

        return Character::query()->where('user_id', $userId)->pluck('id')->contains(function (mixed $id) use ($from, $toSolarsystemId): bool {
            $woke = self::woke((int) $id);

            return $woke !== null && $woke['from_solarsystem_id'] === (int) $from && $woke['to_solarsystem_id'] === $toSolarsystemId;
        });
    }

    /**
     * Location and ship, both from ESI: did the pilot wake up in a clone? Then what the map made of
     * the move is taken back.
     */
    public function check(CharacterStatus $status): bool
    {
        $arrival = self::arrival($status->character_id);
        if ($arrival === null || ! self::undecided($status->character_id, $status->solarsystem_id, $status->getAttribute('station_id'), $status->getAttribute('structure_id'))) {
            return false;
        }
        if ($status->ship_item_id === $arrival['ship_item_id']) {
            return false;
        }

        Cache::forget(self::arrivalKey($status->character_id));
        Cache::put(self::wokeKey($status->character_id), [
            'from_solarsystem_id' => $arrival['from'],
            'to_solarsystem_id' => $arrival['to'],
            'died' => ! $arrival['was_docked'],
            'at' => now()->toIso8601String(),
        ], self::TOLD_FOR_SECONDS);

        try {
            $this->takeBack($status->character_id, $arrival);
        } catch (Throwable $exception) {
            Log::warning(sprintf('Failed to take back the jump of character %d, who woke up in a clone', $status->character_id), ['exception' => $exception]);
        }
        DispatchCharacterStatusEvents::broadcastFor([$status->character_id]);

        return true;
    }

    /**
     * @return array{from: int, to: int, ship_item_id: int, was_docked: bool, at: int, on_map: list<int>}|null
     */
    private static function arrival(int $characterId): ?array
    {
        /** @var array{from: int, to: int, ship_item_id: int, was_docked: bool, at: int, on_map: list<int>}|null $arrival */
        $arrival = Cache::get(self::arrivalKey($characterId));

        return $arrival;
    }

    private static function isDocked(?int $stationId, ?int $structureId): bool
    {
        return (int) $stationId > 0 || (int) $structureId > 0;
    }

    private static function arrivalKey(int $characterId): string
    {
        return 'dr:arrival:'.$characterId;
    }

    private static function wokeKey(int $characterId): string
    {
        return 'dr:woke:'.$characterId;
    }

    /**
     * @param  array{from: int, to: int, ship_item_id: int, was_docked: bool, at: int, on_map: list<int>}  $arrival
     *
     * @throws Throwable
     */
    private function takeBack(int $characterId, array $arrival): void
    {
        $since = now()->setTimestamp($arrival['at'])->subSeconds(2);
        $jumps = MapConnectionJump::query()
            ->where('character_id', $characterId)
            ->where('from_solarsystem_id', $arrival['from'])
            ->where('to_solarsystem_id', $arrival['to'])
            ->where('created_at', '>=', $since)
            ->get();
        MapConnectionJump::query()->whereKey($jumps->modelKeys())->delete();

        // Its pilot's page draws the hole, on the maps that follow the character.
        $maps = Map::query()
            ->whereKey($jumps->pluck('map_id')->unique())
            ->orWhereHas('mapUserSettings', fn (Builder $query) => $query
                ->where('is_tracking', true)
                ->whereHas('user.characters', fn (Builder $query) => $query->where('id', $characterId)))
            ->get();
        foreach ($maps as $map) {
            $connections = MapConnection::query()->connectsSolarsystemsInMap($map->id, $arrival['from'], $arrival['to'])->get();
            foreach ($connections as $connection) {
                // Drawn for this move, and nobody else went through it.
                if ($connection->created_at->gte($since) && ! MapConnectionJump::query()->where('map_connection_id', $connection->id)->exists()) {
                    $this->removeDrawnHole($map, $connection, $arrival);
                } elseif ($jumps->contains('map_connection_id', $connection->id)) {
                    $this->broadcastMapConnection->handle($connection);
                }
            }
        }
    }

    /**
     * @param  array{from: int, to: int, ship_item_id: int, was_docked: bool, at: int, on_map: list<int>}  $arrival
     *
     * @throws Throwable
     */
    private function removeDrawnHole(Map $map, MapConnection $connection, array $arrival): void
    {
        $target = $connection->toMapSolarsystem->solarsystem_id === $arrival['to'] ? $connection->toMapSolarsystem : $connection->fromMapSolarsystem;
        $origin = $connection->toMapSolarsystem->is($target) ? $connection->fromMapSolarsystem : $connection->toMapSolarsystem;

        $removed = DB::transaction(function () use ($connection, $target, $origin, $arrival): ?bool {
            // The hole it was linked to is still there: it keeps its row (deleting a pipe deletes its holes).
            Signature::query()->where('map_connection_id', $connection->id)->where('map_solarsystem_id', $origin->id)->update(['map_connection_id' => null]);
            Signature::query()->where('map_connection_id', $connection->id)->whereNotNull('signature_id')->update(['map_connection_id' => null]);
            $connection->delete();

            if (in_array((int) $target->id, $arrival['on_map'], true) || $target->mapConnections()->exists()) {
                return null;
            }
            // New on the map with nothing known in it: gone. Anything else is only hidden, as it was.
            if ($target->created_at->getTimestamp() >= $arrival['at'] - 2 && ! $target->signatures()->whereNotNull('signature_id')->exists()) {
                return (bool) $target->delete();
            }

            return false;
        });

        $this->mapBroadcaster->connectionsRemoved($map->id, [$connection->id], $removed === true ? [$target->id] : []);
        if ($removed === false) {
            $this->hideMapSolarsystemsAction->handle($map, [$target->id]);
        }
        $this->mapBroadcaster->signaturesChanged($origin);
    }
}
