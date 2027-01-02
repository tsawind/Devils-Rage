<?php

declare(strict_types=1);

namespace App\Console\Commands\Local;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PDO;

/**
 * 1 Jan 2027: the mapper on a pilot's own PC (no server) keeps its maps in one SQLite file. This
 * makes that file's starting point out of a migrated MySQL database: every table, index and link,
 * and what's in them (EVE's systems, ships, wormholes). Older migrations only run on MySQL; newer
 * ones run on the pilot's file like they do on the server.
 */
final class MakeLocalTemplateCommand extends Command
{
    protected $signature = 'local:make-template {path : The SQLite file to write} {--schema= : Also write the tables as SQL to this file} {--no-data : Tables only, and which migrations ran} {--lean : Without what only the server needs}';

    protected $description = 'Make the starting database of the mapper on a PC';

    /** Big, and only asked for with SeAT behind the mapper (--lean leaves them empty). */
    private const array SERVER_ONLY = ['type_attributes', 'type_effects', 'effect_modifiers'];

    /** Rows per insert: SQLite takes at most 32,766 values in one go. */
    private const int ROWS = 200;

    /** Tables up to this many rows go into the SQL file as well. */
    private const int SMALL = 1000;

    public function handle(): int
    {
        $source = DB::connection()->getPdo();
        if ($source->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            $this->error('Run this on a migrated MySQL database.');

            return self::FAILURE;
        }
        $schema = (string) DB::connection()->getDatabaseName();
        $path = (string) $this->argument('path');
        if (file_exists($path)) {
            unlink($path);
        }

        $tables = array_map(strval(...), $this->column($source, "SELECT table_name FROM information_schema.tables WHERE table_schema = ? AND table_type = 'BASE TABLE' ORDER BY table_name", [$schema]));
        $statements = [];
        foreach ($tables as $table) {
            $statements[] = $this->createTable($source, $schema, $table);
            array_push($statements, ...$this->indexes($source, $schema, $table));
        }

        $target = new PDO('sqlite:'.$path, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $target->exec('PRAGMA journal_mode = OFF; PRAGMA synchronous = OFF; PRAGMA foreign_keys = OFF;');
        foreach ($statements as $statement) {
            $target->exec($statement);
        }
        $rows = 0;
        foreach ($tables as $table) {
            if ($table === 'migrations' || (! $this->option('no-data') && ! ($this->option('lean') && in_array($table, self::SERVER_ONLY, true)))) {
                $rows += $this->copy($source, $target, $table);
            }
        }
        $target->exec('ANALYZE');
        $target->exec('VACUUM');

        $file = $this->option('schema');
        if (is_string($file) && $file !== '') {
            file_put_contents($file, implode(";\n", $statements).";\n".$this->smallTables($source, $tables));
        }
        $this->info(sprintf('%d tables, %d rows, %.1f MB', count($tables), $rows, (int) filesize($path) / 1048576));

        return self::SUCCESS;
    }

    private function createTable(PDO $source, string $schema, string $table): string
    {
        $columns = $this->rows($source, 'SELECT column_name AS name, data_type AS type, column_type AS full_type, is_nullable AS nullable, column_default AS fallback, column_key AS col_key, extra FROM information_schema.columns WHERE table_schema = ? AND table_name = ? ORDER BY ordinal_position', [$schema, $table]);
        $primary = array_map(strval(...), $this->column($source, "SELECT column_name FROM information_schema.key_column_usage WHERE table_schema = ? AND table_name = ? AND constraint_name = 'PRIMARY' ORDER BY ordinal_position", [$schema, $table]));

        $parts = [];
        foreach ($columns as $column) {
            $parts[] = $this->columnSql($column, $primary);
        }
        if (count($primary) > 1 || ($primary !== [] && ! $this->isWholeNumber($columns, $primary[0]))) {
            $parts[] = 'PRIMARY KEY ('.implode(', ', array_map(self::quote(...), $primary)).')';
        }
        $links = $this->rows($source, 'SELECT k.constraint_name AS name, k.column_name AS col, k.referenced_table_name AS to_table, k.referenced_column_name AS to_col, r.delete_rule AS on_delete, r.update_rule AS on_update FROM information_schema.key_column_usage k JOIN information_schema.referential_constraints r ON r.constraint_schema = k.table_schema AND r.constraint_name = k.constraint_name AND r.table_name = k.table_name WHERE k.table_schema = ? AND k.table_name = ? AND k.referenced_table_name IS NOT NULL ORDER BY k.constraint_name, k.ordinal_position', [$schema, $table]);
        foreach ($links as $link) {
            $parts[] = sprintf('FOREIGN KEY (%s) REFERENCES %s (%s) ON DELETE %s ON UPDATE %s', self::quote((string) $link['col']), self::quote((string) $link['to_table']), self::quote((string) $link['to_col']), $link['on_delete'], $link['on_update']);
        }

        return sprintf("CREATE TABLE %s (\n  %s\n)", self::quote($table), implode(",\n  ", $parts));
    }

    /**
     * @param  array<string, string|int|null>  $column
     * @param  list<string>  $primary
     */
    private function columnSql(array $column, array $primary): string
    {
        $name = (string) $column['name'];
        $type = match ((string) $column['type']) {
            'tinyint', 'smallint', 'mediumint', 'int', 'bigint' => 'INTEGER',
            'double', 'float' => 'REAL',
            'decimal' => 'NUMERIC',
            'datetime', 'timestamp', 'date' => 'DATETIME',
            'blob', 'mediumblob', 'longblob', 'varbinary', 'binary' => 'BLOB',
            default => 'TEXT',
        };
        if ($type === 'INTEGER' && $primary === [$name]) {
            return self::quote($name).' INTEGER PRIMARY KEY'.(str_contains((string) $column['extra'], 'auto_increment') ? ' AUTOINCREMENT' : '').' NOT NULL';
        }
        $sql = self::quote($name).' '.$type.($column['nullable'] === 'NO' ? ' NOT NULL' : '');
        $fallback = $column['fallback'];
        if ($fallback !== null && mb_strtoupper((string) $fallback) !== 'NULL') {
            $plain = str_starts_with(mb_strtoupper((string) $fallback), 'CURRENT_TIMESTAMP') ? 'CURRENT_TIMESTAMP' : (in_array($type, ['INTEGER', 'REAL', 'NUMERIC'], true) ? (string) $fallback : "'".str_replace("'", "''", (string) $fallback)."'");
            $sql .= ' DEFAULT '.$plain;
        }

        // MySQL's texts don't care about capitals when compared; neither must these.
        return $sql.($type === 'TEXT' && $column['type'] !== 'json' ? ' COLLATE NOCASE' : '');
    }

    /**
     * @param  list<array<string, string|int|null>>  $columns
     */
    private function isWholeNumber(array $columns, string $name): bool
    {
        foreach ($columns as $column) {
            if ($column['name'] === $name) {
                return str_ends_with((string) $column['type'], 'int');
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function indexes(PDO $source, string $schema, string $table): array
    {
        $found = [];
        foreach ($this->rows($source, "SELECT index_name AS name, non_unique AS many, column_name AS col FROM information_schema.statistics WHERE table_schema = ? AND table_name = ? AND index_name <> 'PRIMARY' ORDER BY index_name, seq_in_index", [$schema, $table]) as $row) {
            $found[(string) $row['name']]['many'] = (int) $row['many'];
            $found[(string) $row['name']]['cols'][] = self::quote((string) $row['col']);
        }
        $statements = [];
        foreach ($found as $name => $index) {
            // Index names are shared by all of SQLite's tables. Laravel's own already start with the table.
            $own = str_starts_with($name, $table.'_') ? $name : $table.'_'.$name;
            $statements[] = sprintf('CREATE %sINDEX %s ON %s (%s)', $index['many'] === 0 ? 'UNIQUE ' : '', self::quote($own), self::quote($table), implode(', ', $index['cols']));
        }

        return $statements;
    }

    private function copy(PDO $source, PDO $target, string $table): int
    {
        $query = $source->query('SELECT * FROM `'.$table.'`');
        if ($query === false) {
            return 0;
        }
        $count = 0;
        $batch = [];
        $target->beginTransaction();
        while (is_array($row = $query->fetch(PDO::FETCH_ASSOC))) {
            $batch[] = $row;
            $count++;
            if (count($batch) === self::ROWS) {
                $this->insert($target, $table, $batch);
                $batch = [];
            }
        }
        $this->insert($target, $table, $batch);
        $target->commit();

        return $count;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function insert(PDO $target, string $table, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $names = array_keys($rows[0]);
        $one = '('.implode(',', array_fill(0, count($names), '?')).')';
        $target->prepare(sprintf('INSERT INTO %s (%s) VALUES %s', self::quote($table), implode(',', array_map(self::quote(...), $names)), implode(',', array_fill(0, count($rows), $one))))
            ->execute(array_merge(...array_map(array_values(...), $rows)));
    }

    /**
     * What migrations put in by themselves (which ran, EVE's scopes, signature types), for the tests.
     *
     * @param  list<string>  $tables
     */
    private function smallTables(PDO $source, array $tables): string
    {
        $lines = [];
        foreach ($tables as $table) {
            $rows = $this->rows($source, 'SELECT * FROM `'.$table.'` LIMIT '.(self::SMALL + 1), []);
            if (count($rows) > self::SMALL) {
                continue;
            }
            foreach ($rows as $row) {
                $values = array_map(fn (string|int|null $value): string => $value === null ? 'NULL' : "'".str_replace("'", "''", (string) $value)."'", $row);
                $lines[] = sprintf('INSERT INTO %s VALUES(%s);', self::quote($table), implode(',', $values));
            }
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  list<string>  $with
     * @return list<array<string, string|int|null>>
     */
    private function rows(PDO $source, string $sql, array $with): array
    {
        $query = $source->prepare($sql);
        $query->execute($with);

        /** @var list<array<string, string|int|null>> $rows */
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);

        return array_map(fn (array $row): array => array_change_key_case($row), $rows);
    }

    /**
     * @param  list<string>  $with
     * @return list<string|int|null>
     */
    private function column(PDO $source, string $sql, array $with): array
    {
        return array_map(fn (array $row): string|int|null => array_first($row), $this->rows($source, $sql, $with));
    }

    private static function quote(string $name): string
    {
        return '"'.$name.'"';
    }
}
