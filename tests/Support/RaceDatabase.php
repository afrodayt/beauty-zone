<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Connection of VisitRaceTest and its worker to a disposable MariaDB/MySQL database. Uses only BZ_RACE_*
 * variables, never the DB_* ones of the application, and refuses other hosts and database names.
 */
class RaceDatabase
{
    public static function isConfigured(): bool
    {
        return (string) getenv('BZ_RACE_DATABASE') !== '';
    }

    public static function connect(): void
    {
        $host = getenv('BZ_RACE_HOST') ?: '127.0.0.1';
        $port = (string) getenv('BZ_RACE_PORT');
        $database = (string) getenv('BZ_RACE_DATABASE');

        if (! in_array($host, ['127.0.0.1', 'localhost', '::1'], true)
            || ! ctype_digit($port)
            || preg_match('/^bz_race_[a-z0-9_]+$/', $database) !== 1) {
            throw new RuntimeException('BZ_RACE_* must name a local server, its port and a database called bz_race_<name>.');
        }

        config([
            'database.default' => 'race',
            'database.connections.race' => [
                'driver' => getenv('BZ_RACE_DRIVER') ?: 'mariadb',
                'host' => $host,
                'port' => $port,
                'database' => $database,
                'username' => (string) getenv('BZ_RACE_USERNAME'),
                'password' => (string) getenv('BZ_RACE_PASSWORD'),
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
                'strict' => true,
            ],
        ]);
        DB::purge('race');
        // A broken test fails instead of hanging. Isolation settings stay as the server has them.
        DB::statement('SET SESSION innodb_lock_wait_timeout = 20');
    }
}
