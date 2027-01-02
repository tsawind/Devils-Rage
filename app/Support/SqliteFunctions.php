<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Events\ConnectionEstablished;
use Pdo\Sqlite;

/** 1 Jan 2027: the few MySQL functions the mapper's queries use, for the mapper on a PC (SQLite). */
final class SqliteFunctions
{
    public static function add(ConnectionEstablished $event): void
    {
        if ($event->connection->getDriverName() !== 'sqlite') {
            return;
        }
        // Asked for its connection before its file exists (the code checker does that): nothing to add to.
        $database = (string) $event->connection->getDatabaseName();
        if ($database !== ':memory:' && ! is_file($database)) {
            return;
        }
        $pdo = $event->connection->getPdo();
        $functions = [
            'CHAR_LENGTH' => [fn (mixed $text): ?int => $text === null ? null : mb_strlen((string) $text), 1],
            'JSON_UNQUOTE' => [fn (mixed $value): mixed => $value, 1],
            'NOW' => [fn (): string => now()->toDateTimeString(), 0],
        ];
        foreach ($functions as $name => [$function, $arguments]) {
            // PHP 8.4 has its own class for SQLite connections; its name for this is another.
            if ($pdo instanceof Sqlite) {
                $pdo->createFunction($name, $function, $arguments);
            } else {
                $pdo->sqliteCreateFunction($name, $function, $arguments);
            }
        }
    }
}
