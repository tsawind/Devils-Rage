<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\IntelEntry;
use App\Models\IntelStructure;
use App\Models\Map;
use App\Models\MapConnection;
use App\Models\MapConnectionJump;
use App\Models\MapSolarsystem;
use App\Models\MapSolarsystemDetails;
use App\Models\Signature;
use App\Support\Broadcasting\MapBroadcaster;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 1 Jan 2027: what a pilot did on his own PC's copy of the corp's map goes back to the corp's map.
 * The corp's map always wins: only what nobody touched there meanwhile is changed or taken off, and
 * what's new on the PC is added once.
 */
final class MapCopyChanges
{
    /**
     * What may go back, and which columns. Parents first.
     *
     * @var array<string, list<string>>
     */
    public const array COLUMNS = [
        'map_solarsystem_details' => ['solarsystem_id', 'occupier_alias', 'home_of', 'status', 'notes'],
        'map_solarsystems' => ['solarsystem_id', 'map_solarsystem_details_id', 'alias', 'position_x', 'position_y', 'pinned', 'scanned_at', 'hidden_at', 'kept_as_side_chain', 'hole_slot_high'],
        'map_connections' => ['from_map_solarsystem_id', 'to_map_solarsystem_id', 'wormhole_id', 'type', 'mass_status', 'mass_status_updated_at', 'mass_status_set_by_name', 'ship_size', 'lifetime', 'lifetime_updated_at', 'eol_since', 'critical_since', 'imminent_since', 'connected_at', 'preserve_mass'],
        'signatures' => ['map_solarsystem_id', 'signature_id', 'alias', 'is_static', 'is_wandering', 'scan_level', 'map_connection_id', 'wormhole_id', 'signature_category_id', 'signature_type_id', 'raw_type_name', 'created_by_name', 'mass_status', 'ship_size', 'lifetime', 'lifetime_updated_at', 'eol_since', 'critical_since', 'imminent_since'],
        'map_connection_jumps' => ['map_connection_id', 'character_id', 'from_solarsystem_id', 'to_solarsystem_id', 'ship_type_id', 'ship_name', 'mass', 'is_manual', 'is_hot', 'is_thread', 'side', 'ship_class', 'direction_known', 'created_at'],
        'intel_structures' => ['solarsystem_id', 'kind', 'eve_id', 'name', 'owner', 'location', 'state', 'vulnerable_window', 'timer_at', 'fit', 'note', 'seen_at', 'created_by_name'],
        'intel_entries' => ['solarsystem_id', 'intel_structure_id', 'kind', 'body', 'data', 'author_name', 'created_at'],
    ];

    /** @var array<string, class-string<Model>> */
    private const array MODELS = [
        'map_solarsystem_details' => MapSolarsystemDetails::class,
        'map_solarsystems' => MapSolarsystem::class,
        'map_connections' => MapConnection::class,
        'signatures' => Signature::class,
        'map_connection_jumps' => MapConnectionJump::class,
        'intel_structures' => IntelStructure::class,
        'intel_entries' => IntelEntry::class,
    ];

    /** Columns holding another row's number, and whose. */
    private const array LINKS = [
        'map_solarsystem_details_id' => 'map_solarsystem_details',
        'from_map_solarsystem_id' => 'map_solarsystems',
        'to_map_solarsystem_id' => 'map_solarsystems',
        'map_solarsystem_id' => 'map_solarsystems',
        'map_connection_id' => 'map_connections',
        'intel_structure_id' => 'intel_structures',
    ];

    /** Tables whose rows can be taken off the corp's map from a PC. */
    private const array REMOVABLE = ['signatures', 'map_connections', 'map_solarsystems'];

    /**
     * On the PC: everything that's different from the copy it got.
     *
     * @return array{at: string, wormholes: array<int, string>, created: array<string, list<array<string, mixed>>>, changed: array<string, list<array{id: int, was: array<string, mixed>, now: array<string, mixed>}>>, removed: array<string, list<int>>}|null
     */
    public static function here(int $mapId): ?array
    {
        $kept = MapCopy::asItCame($mapId);
        if ($kept === null) {
            return null;
        }
        $now = MapCopy::rows($mapId);
        $changes = ['at' => $kept['at'], 'wormholes' => DB::table('wormholes')->pluck('name', 'id')->all(), 'created' => [], 'changed' => [], 'removed' => []];
        foreach (self::COLUMNS as $table => $columns) {
            $keep = array_flip($columns);
            $before = array_column($kept['rows'][$table] ?? [], null, 'id');
            $after = array_column($now[$table], null, 'id');
            foreach ($after as $id => $row) {
                if (! isset($before[$id])) {
                    $changes['created'][$table][] = ['id' => $id] + array_intersect_key($row, $keep);

                    continue;
                }
                $mine = array_filter(array_intersect_key($row, $keep), fn (mixed $value, string $column): bool => ! self::same($value, $before[$id][$column] ?? null), ARRAY_FILTER_USE_BOTH);
                if ($mine !== []) {
                    $changes['changed'][$table][] = ['id' => $id, 'was' => array_intersect_key($before[$id], $mine), 'now' => $mine];
                }
            }
            if (in_array($table, self::REMOVABLE, true)) {
                $changes['removed'][$table] = array_values(array_diff(array_keys($before), array_keys($after)));
            }
        }

        return $changes;
    }

    /**
     * On the corp's mapper: takes them in.
     *
     * @param  array<string, mixed>  $changes
     * @return array{added: int, changed: int, removed: int, left: int} left: somebody was there first
     *
     * @throws Throwable
     */
    public static function takeIn(Map $map, array $changes): array
    {
        $done = DB::transaction(function () use ($map, $changes): array {
            $done = ['added' => 0, 'changed' => 0, 'removed' => 0, 'left' => 0];
            $wormholes = DB::table('wormholes')->pluck('id', 'name')->all();
            $named = (array) ($changes['wormholes'] ?? []);
            // Numbers given out on the PC, and what each row is here.
            $here = [];
            foreach (array_keys(self::COLUMNS) as $table) {
                foreach ((array) ($changes['created'][$table] ?? []) as $row) {
                    $row = self::translate($table, (array) $row, $here, $wormholes, $named, $map->id);
                    if ($row === null) {
                        $done['left']++;

                        continue;
                    }
                    [$id, $new] = self::add($table, $row, $map->id);
                    $here[$table][(int) $row['id']] = $id;
                    $new ? $done['added']++ : $done['left']++;
                }
                foreach ((array) ($changes['changed'][$table] ?? []) as $change) {
                    self::change($table, (array) $change, $here, $wormholes, $named, $map->id) ? $done['changed']++ : $done['left']++;
                }
            }
            foreach (self::REMOVABLE as $table) {
                foreach ((array) ($changes['removed'][$table] ?? []) as $id) {
                    $gone = self::remove($table, (int) $id, $map->id, (string) ($changes['at'] ?? ''));
                    $done[$gone ? 'removed' : 'left']++;
                }
            }

            return $done;
        });
        app(MapBroadcaster::class)->resync($map->id);

        return $done;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, array<int, int>>  $here
     * @param  array<string, int>  $wormholes
     * @param  array<int|string, mixed>  $named
     * @return array<string, mixed>|null null: what it belongs to isn't on the map any more
     */
    private static function translate(string $table, array $row, array $here, array $wormholes, array $named, int $mapId): ?array
    {
        $row = array_intersect_key($row, array_flip([...self::COLUMNS[$table], 'id']));
        foreach (self::LINKS as $column => $to) {
            if (! isset($row[$column])) {
                continue;
            }
            $id = $here[$to][(int) $row[$column]] ?? (int) $row[$column];
            if (! MapCopy::rowsOf($to, $mapId)->where('id', $id)->exists()) {
                if ($table !== 'map_connection_jumps' && $column !== 'map_connection_id' && $column !== 'intel_structure_id') {
                    return null;
                }
                $id = null;
            }
            $row[$column] = $id;
        }
        if (isset($row['wormhole_id'])) {
            $row['wormhole_id'] = $wormholes[(string) ($named[(int) $row['wormhole_id']] ?? '')] ?? null;
        }
        if (isset($row['character_id']) && ! DB::table('characters')->where('id', $row['character_id'])->exists()) {
            $row['character_id'] = null;
        }

        return $row;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{0: int, 1: bool} its number here, and whether it's new
     */
    private static function add(string $table, array $row, int $mapId): array
    {
        $rows = MapCopy::rowsOf($table, $mapId);
        $same = match ($table) {
            'map_solarsystem_details', 'map_solarsystems' => $rows->where('solarsystem_id', $row['solarsystem_id'])->value('id'),
            'map_connections' => $rows->whereIn('from_map_solarsystem_id', [$row['from_map_solarsystem_id'], $row['to_map_solarsystem_id']])->whereIn('to_map_solarsystem_id', [$row['from_map_solarsystem_id'], $row['to_map_solarsystem_id']])->value('id'),
            'signatures' => ($row['signature_id'] ?? null) === null ? null : $rows->where('map_solarsystem_id', $row['map_solarsystem_id'])->where('signature_id', $row['signature_id'])->value('id'),
            'map_connection_jumps' => $rows->where('character_id', $row['character_id'] ?? null)->where('to_solarsystem_id', $row['to_solarsystem_id'])->where('created_at', $row['created_at'])->value('id'),
            'intel_structures' => ($row['eve_id'] ?? null) === null ? null : $rows->where('eve_id', $row['eve_id'])->value('id'),
            default => null,
        };
        if ($same !== null) {
            return [(int) $same, false];
        }
        $class = self::MODELS[$table];
        $model = new $class;
        $values = array_diff_key($row, ['id' => 1]) + ($table === 'signatures' ? [] : ['map_id' => $mapId]);
        // Through the model: a value the mapper doesn't know stops everything, nothing half goes in.
        $model->forceFill(self::decoded($table, $values))->saveQuietly();

        return [(int) $model->getKey(), true];
    }

    /**
     * @param  array<string, mixed>  $change
     * @param  array<string, array<int, int>>  $here
     * @param  array<string, int>  $wormholes
     * @param  array<int|string, mixed>  $named
     */
    private static function change(string $table, array $change, array $here, array $wormholes, array $named, int $mapId): bool
    {
        $id = (int) ($change['id'] ?? 0);
        $now = (array) MapCopy::rowsOf($table, $mapId)->where('id', $id)->first();
        $mine = self::translate($table, (array) ($change['now'] ?? []), $here, $wormholes, $named, $mapId);
        if ($now === [] || $mine === null) {
            return false;
        }
        $was = (array) ($change['was'] ?? []);
        if (isset($was['wormhole_id'])) {
            $was['wormhole_id'] = $wormholes[(string) ($named[(int) $was['wormhole_id']] ?? '')] ?? null;
        }
        // Only what nobody changed on the corp's map since the copy was made.
        $free = array_filter(array_diff_key($mine, ['id' => 1, 'created_at' => 1, 'solarsystem_id' => 1]), fn (mixed $value, string $column): bool => self::same($now[$column] ?? null, $was[$column] ?? null), ARRAY_FILTER_USE_BOTH);
        if ($free === []) {
            return false;
        }
        $model = self::MODELS[$table]::query()->find($id);
        if (! $model instanceof Model) {
            return false;
        }
        $model->forceFill(self::decoded($table, $free))->saveQuietly();

        return true;
    }

    private static function remove(string $table, int $id, int $mapId, string $at): bool
    {
        $row = (array) MapCopy::rowsOf($table, $mapId)->where('id', $id)->first();
        $since = rescue(fn (): \Carbon\CarbonImmutable => \Carbon\CarbonImmutable::parse($at), report: false);
        if ($row === [] || $at === '' || $since === null || $since->isBefore($row['updated_at'])) {
            return false;
        }
        if ($table === 'map_solarsystems') {
            $busy = DB::table('signatures')->where('map_solarsystem_id', $id)->where('updated_at', '>', $since)->exists()
                || DB::table('map_connections')->where(fn ($query) => $query->where('from_map_solarsystem_id', $id)->orWhere('to_map_solarsystem_id', $id))->where('updated_at', '>', $since)->exists();
            if ($busy) {
                return false;
            }
        }
        DB::table($table)->where('id', $id)->delete();

        return true;
    }

    /**
     * JSON columns come as text; the models want what's in them.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function decoded(string $table, array $values): array
    {
        if ($table === 'intel_entries' && is_string($values['data'] ?? null)) {
            $values['data'] = json_decode($values['data'], true);
        }

        return $values;
    }

    private static function same(mixed $one, mixed $other): bool
    {
        if ($one === null || $other === null) {
            return $one === $other;
        }

        return (string) $one === (string) $other || (is_numeric($one) && is_numeric($other) && (float) $one === (float) $other);
    }
}
