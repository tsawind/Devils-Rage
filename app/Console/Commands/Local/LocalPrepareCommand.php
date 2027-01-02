<?php

declare(strict_types=1);

namespace App\Console\Commands\Local;

use App\Support\MapCopy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * 1 Jan 2027: before the mapper on a PC starts: its database is there (made from the template), has
 * every change the newer version brought, and EVE's own data (systems, ships) as new as the template's.
 */
final class LocalPrepareCommand extends Command
{
    protected $signature = 'local:prepare {template : The starting database that came with this version}';

    protected $description = 'Make or update the database of the mapper on a PC';

    /** EVE's own data: the same for everyone, never changed by a pilot. */
    private const array FROM_EVE = [
        'regions', 'constellations', 'solarsystems', 'categories', 'groups', 'types', 'celestials', 'stations', 'factions', 'races', 'bloodlines',
        'wormholes', 'wormhole_effects', 'wormhole_systems', 'wormhole_statics', 'signature_categories', 'signature_types', 'icons', 'graphics', 'market_groups', 'meta_groups', 'units', 'attributes',
    ];

    public function handle(): int
    {
        $template = (string) $this->argument('template');
        $file = (string) config('database.connections.sqlite.database');
        if (! is_file($template) || DB::getDefaultConnection() !== 'sqlite') {
            $this->error('No template, or not a mapper on a PC.');

            return self::FAILURE;
        }
        $version = hash_file('sha256', $template);
        $done = $file.'.eve';
        if (! is_file($file) || filesize($file) === 0) {
            // Under another name first: a copy that was cut off is never taken for the real one.
            if (! copy($template, $file.'.new') || ! rename($file.'.new', $file)) {
                throw new RuntimeException('Could not make the mapper\'s database.');
            }
            DB::purge();
            // Own maps get numbers far above the corp's, so a copy of the corp's fits beside them.
            foreach (['maps', 'users', ...array_keys(MapCopy::TABLES)] as $table) {
                DB::table('sqlite_sequence')->updateOrInsert(['name' => $table], ['seq' => MapCopy::OWN_IDS_FROM]);
            }
            $this->call('migrate', ['--force' => true]);
            file_put_contents($done, $version);
            $this->info('made');

            return self::SUCCESS;
        }
        $this->call('migrate', ['--force' => true]);
        if (! is_file($done) || file_get_contents($done) !== $version) {
            $this->newFromEve($template);
            file_put_contents($done, $version);
            $this->info('EVE data updated');
        }
        $this->info('ready');

        return self::SUCCESS;
    }

    private function newFromEve(string $template): void
    {
        // Rows are replaced, not taken away: nothing that points at them may go with them.
        DB::statement('PRAGMA foreign_keys = OFF');
        DB::statement('ATTACH DATABASE ? AS fresh', [$template]);
        foreach (self::FROM_EVE as $table) {
            $theirs = array_map(fn (object $column): string => (string) $column->name, DB::select("PRAGMA fresh.table_info('{$table}')"));
            $columns = implode(', ', array_map(fn (string $name): string => '"'.$name.'"', array_values(array_intersect($theirs, Schema::getColumnListing($table)))));
            if ($columns !== '') {
                DB::statement("INSERT OR REPLACE INTO main.\"{$table}\" ({$columns}) SELECT {$columns} FROM fresh.\"{$table}\"");
            }
        }
        DB::statement('DETACH DATABASE fresh');
        DB::statement('PRAGMA foreign_keys = ON');
    }
}
