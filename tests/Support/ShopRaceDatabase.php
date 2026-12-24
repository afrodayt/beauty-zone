<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Isolated test connection: never uses application's DB_* settings. */
final class ShopRaceDatabase
{
    public static function isConfigured(): bool
    {
        return (string) getenv('BZ_SHOP_RACE_DATABASE') !== '';
    }

    public static function connect(): void
    {
        $host = getenv('BZ_SHOP_RACE_HOST') ?: '127.0.0.1';
        $port = (string) getenv('BZ_SHOP_RACE_PORT');
        $database = (string) getenv('BZ_SHOP_RACE_DATABASE');

        if (! in_array($host, ['127.0.0.1', 'localhost', '::1'], true)
            || ! ctype_digit($port)
            || preg_match('/^bz_shop_race_[a-z0-9_]+$/', $database) !== 1) {
            throw new RuntimeException('Use a disposable local BZ_SHOP_RACE_* database named bz_shop_race_<name>.');
        }

        config([
            'database.default' => 'shop_race',
            'database.connections.shop_race' => [
                'driver' => getenv('BZ_SHOP_RACE_DRIVER') ?: 'mariadb',
                'host' => $host, 'port' => $port, 'database' => $database,
                'username' => (string) getenv('BZ_SHOP_RACE_USERNAME'),
                'password' => (string) getenv('BZ_SHOP_RACE_PASSWORD'),
                'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true,
            ],
        ]);
        DB::purge('shop_race');
        DB::statement('SET SESSION innodb_lock_wait_timeout = 20');
    }
}
