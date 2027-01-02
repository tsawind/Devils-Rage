<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\AppSetting;
use App\Models\Map;
use App\Support\Broadcasting\MapBroadcaster;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * 1 Jan 2027: a whole map, row by row, for the mapper on a pilot's own PC: everything on it as the
 * corp's mapper has it, under the same numbers. What's nobody else's (share links, webhooks, who may
 * see it, other people's settings, cameras) never goes along. Changes made on the PC can go back
 * (MapCopyChanges).
 */
final class MapCopy
{
    public const int VERSION = 1;

    /** Own maps made on a PC start here, far above any number the corp's mapper has given out. */
    public const int OWN_IDS_FROM = 1_000_000_000;

    /**
     * Parents first. Each: how a map's rows are found.
     *
     * @var array<string, string>
     */
    public const array TABLES = [
        'map_solarsystem_details' => 'map',
        'map_solarsystems' => 'map',
        'map_connections' => 'map',
        'signatures' => 'map_solarsystem_id',
        'map_connection_jumps' => 'map',
        'mass_observations' => 'map_connection_id',
        'map_route_solarsystems' => 'map',
        'map_ignored_solarsystems' => 'map',
        'intel_structures' => 'map',
        'intel_entries' => 'map',
        'intel_group_members' => 'map',
        'map_visitors' => 'map',
    ];

    /** The map's own row: only how it looks and behaves. */
    private const array MAP_KEEPS_PRIVATE = ['is_public', 'share_token', 'background_image_path'];

    /** Columns that point at people or files only the corp's mapper has. */
    private const array NOT_ALONG = ['armed_by_user_id', 'image_path'];

    private const int ROWS = 300;

    /** Jumps and scans older than this stay behind. */
    private const int DAYS = 30;

    /**
     * @return array{version: int, map: array<string, mixed>, rows: array<string, list<array<string, mixed>>>, wormholes: array<int, string>, characters: list<array{id: int, name: string}>, at: string, looks: string}
     */
    public static function of(Map $map): array
    {
        $own = (array) DB::table('maps')->where('id', $map->id)->first();
        $rows = [];
        foreach (array_keys(self::TABLES) as $table) {
            $query = self::rowsOf($table, $map->id);
            if (in_array($table, ['map_connection_jumps', 'intel_entries'], true)) {
                $query->where('created_at', '>=', now()->subDays(self::DAYS));
            }
            $rows[$table] = array_values($query->orderBy('id')->get()->map(fn (object $row): array => array_diff_key((array) $row, array_flip(self::NOT_ALONG)))->all());
        }
        $pilots = array_values(array_unique(array_filter(array_column($rows['map_connection_jumps'], 'character_id'))));

        return [
            'version' => self::VERSION,
            'map' => array_diff_key($own, array_flip(self::MAP_KEEPS_PRIVATE)),
            'rows' => $rows,
            // Numbered when EVE's data was loaded, so the PC's may differ: by name.
            'wormholes' => DB::table('wormholes')->pluck('name', 'id')->all(),
            'characters' => array_values(DB::table('characters')->whereIn('id', $pilots)->get(['id', 'name'])->map(fn (object $row): array => ['id' => (int) $row->id, 'name' => (string) $row->name])->all()),
            'at' => now()->toIso8601String(),
            'looks' => self::looks($map->id),
        ];
    }

    /**
     * Puts a copy in place of what this PC has of that map.
     *
     * @param  array<string, mixed>  $copy
     *
     * @throws Throwable
     */
    public static function take(array $copy, int $accessor): Map
    {
        $id = (int) $copy['map']['id'];
        $wormholes = self::sameWormholes((array) $copy['wormholes']);
        $systems = self::known('solarsystems', [...self::used($copy, 'solarsystem_id'), ...self::used($copy, 'from_solarsystem_id'), ...self::used($copy, 'to_solarsystem_id')]);
        $ships = self::known('types', self::used($copy, 'ship_type_id'));

        DB::transaction(function () use ($copy, $id, $wormholes, $systems, $ships, $accessor): void {
            if (DB::getDriverName() === 'sqlite') {
                DB::statement('PRAGMA defer_foreign_keys = ON');
            }
            foreach ((array) $copy['characters'] as $pilot) {
                DB::table('characters')->insertOrIgnore(['id' => (int) $pilot['id'], 'name' => (string) $pilot['name'], 'created_at' => now(), 'updated_at' => now()]);
            }
            $map = self::only('maps', (array) $copy['map']);
            foreach (['home_solarsystem_id', 'rally_solarsystem_id', 'rage_roll_solarsystem_id'] as $column) {
                if (isset($map[$column]) && ! DB::table('solarsystems')->where('id', $map[$column])->exists()) {
                    $map[$column] = null;
                }
            }
            DB::table('maps')->updateOrInsert(['id' => $id], array_diff_key($map, ['id' => 1]));
            if (! DB::table('map_access')->where('map_id', $id)->where('is_owner', true)->exists()) {
                DB::table('map_access')->insert(['map_id' => $id, 'accessible_type' => \App\Models\Character::class, 'accessible_id' => $accessor, 'permission' => 'manager', 'is_owner' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
            foreach (array_reverse(array_keys(self::TABLES)) as $table) {
                DB::table($table)->whereIn('id', self::rowsOf($table, $id)->pluck('id'))->delete();
            }
            $left = [];
            foreach (array_keys(self::TABLES) as $table) {
                $put = [];
                foreach ((array) ($copy['rows'][$table] ?? []) as $row) {
                    $row = self::fits($table, (array) $row, $wormholes, $systems, $ships, $left);
                    if ($row !== null) {
                        $put[] = $row;
                    }
                }
                foreach (array_chunk($put, self::ROWS) as $chunk) {
                    DB::table($table)->insert($chunk);
                }
                $left[$table] = array_flip(array_column($put, 'id'));
            }
        });

        // As it came in here, for what changes afterwards (MapCopyChanges).
        Storage::put(self::file($id), json_encode(['at' => $copy['at'], 'rows' => self::rows($id)], JSON_THROW_ON_ERROR));
        AppSetting::query()->updateOrCreate(['key' => self::key($id)], ['value' => ['at' => $copy['at'], 'looks' => self::looks($id), 'there' => (string) ($copy['looks'] ?? '')]]);
        $map = Map::query()->findOrFail($id);
        app(MapBroadcaster::class)->resync($map->id);

        return $map;
    }

    /** Changed on this PC since it was copied: a new copy would throw that away. */
    public static function changedHere(int $mapId): bool
    {
        $note = self::note($mapId);

        return $note !== null && $note['looks'] !== self::looks($mapId);
    }

    /**
     * @return array{at: string, looks: string, there: string}|null when it was copied, how it looked then, here and on the corp's mapper
     */
    public static function note(int $mapId): ?array
    {
        $note = AppSetting::query()->where('key', self::key($mapId))->first()?->value;

        return is_array($note) && isset($note['at'], $note['looks']) ? ['at' => (string) $note['at'], 'looks' => (string) $note['looks'], 'there' => (string) ($note['there'] ?? '')] : null;
    }

    /**
     * The copy as it came in.
     *
     * @return array{at: string, rows: array<string, list<array<string, mixed>>>}|null
     */
    public static function asItCame(int $mapId): ?array
    {
        $text = Storage::get(self::file($mapId));
        $kept = $text === null ? null : json_decode($text, true);

        return is_array($kept) && isset($kept['at'], $kept['rows']) ? $kept : null;
    }

    /**
     * What goes back to the corp's mapper, as it is now.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public static function rows(int $mapId): array
    {
        $rows = [];
        foreach (array_keys(MapCopyChanges::COLUMNS) as $table) {
            $rows[$table] = array_values(self::rowsOf($table, $mapId)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all());
        }

        return $rows;
    }

    /** Every table a map's rows are in, filtered to that map. */
    public static function rowsOf(string $table, int $mapId): Builder
    {
        $query = DB::table($table);

        return match (self::TABLES[$table]) {
            'map' => $query->where('map_id', $mapId),
            'map_solarsystem_id' => $query->whereIn('map_solarsystem_id', DB::table('map_solarsystems')->where('map_id', $mapId)->select('id')),
            default => $query->whereIn('map_connection_id', DB::table('map_connections')->where('map_id', $mapId)->select('id')),
        };
    }

    /** What's on the map, in one line: pilots jumping about isn't a change, systems and holes are. */
    public static function looks(int $mapId): string
    {
        $parts = [];
        foreach (['map_solarsystem_details', 'map_solarsystems', 'map_connections', 'signatures', 'intel_structures', 'intel_entries'] as $table) {
            $parts[] = self::rowsOf($table, $mapId)->count().'/'.self::rowsOf($table, $mapId)->max('updated_at');
        }

        return hash('sha256', implode('|', $parts));
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<int, int>  $wormholes
     * @param  array<int, int>  $systems
     * @param  array<int, int>  $ships
     * @param  array<string, array<int, int>>  $left  what went in already, by table
     * @return array<string, mixed>|null null: it hangs on something this PC doesn't know
     */
    private static function fits(string $table, array $row, array $wormholes, array $systems, array $ships, array $left): ?array
    {
        $row = self::only($table, $row);
        foreach (['solarsystem_id', 'from_solarsystem_id', 'to_solarsystem_id'] as $column) {
            if (isset($row[$column]) && ! isset($systems[(int) $row[$column]])) {
                return null;
            }
        }
        if (isset($row['ship_type_id']) && ! isset($ships[(int) $row['ship_type_id']])) {
            $row['ship_type_id'] = null;
        }
        if (isset($row['wormhole_id'])) {
            $row['wormhole_id'] = $wormholes[(int) $row['wormhole_id']] ?? null;
        }
        $parents = [
            'map_solarsystem_details_id' => ['map_solarsystem_details', true],
            'from_map_solarsystem_id' => ['map_solarsystems', true],
            'to_map_solarsystem_id' => ['map_solarsystems', true],
            'map_solarsystem_id' => ['map_solarsystems', true],
            'map_connection_id' => ['map_connections', $table === 'mass_observations'],
            'intel_structure_id' => ['intel_structures', false],
        ];
        foreach ($parents as $column => [$parent, $needed]) {
            if (isset($row[$column]) && ! isset($left[$parent][(int) $row[$column]])) {
                if ($needed) {
                    return null;
                }
                $row[$column] = null;
            }
        }

        return $row;
    }

    /**
     * Only columns this version of the mapper has, all of them on every row.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function only(string $table, array $row): array
    {
        /** @var array<string, list<string>> $columns */
        static $columns = [];
        $columns[$table] ??= array_values(array_diff(Schema::getColumnListing($table), self::NOT_ALONG, $table === 'maps' ? self::MAP_KEEPS_PRIVATE : []));

        return array_intersect_key($row, array_flip($columns[$table]));
    }

    /**
     * @param  array<int|string, mixed>  $theirs  name by their number
     * @return array<int, int> ours by their number
     */
    private static function sameWormholes(array $theirs): array
    {
        $ours = DB::table('wormholes')->pluck('id', 'name')->all();
        $same = [];
        foreach ($theirs as $id => $name) {
            if (isset($ours[$name])) {
                $same[(int) $id] = (int) $ours[$name];
            }
        }

        return $same;
    }

    /**
     * @param  array<string, mixed>  $copy
     * @return list<int>
     */
    private static function used(array $copy, string $column): array
    {
        $ids = [];
        foreach ((array) $copy['rows'] as $rows) {
            foreach ((array) $rows as $row) {
                if (isset($row[$column])) {
                    $ids[(int) $row[$column]] = true;
                }
            }
        }

        return array_keys($ids);
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, int>
     */
    private static function known(string $table, array $ids): array
    {
        $known = [];
        foreach (array_chunk($ids, 5000) as $chunk) {
            foreach (DB::table($table)->whereIn('id', $chunk)->pluck('id') as $id) {
                $known[(int) $id] = (int) $id;
            }
        }

        return $known;
    }

    private static function file(int $mapId): string
    {
        return 'map-copies/'.$mapId.'.json';
    }

    private static function key(int $mapId): string
    {
        return 'map-copy:'.$mapId;
    }
}
