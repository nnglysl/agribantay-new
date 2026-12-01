<?php

namespace Database\Seeders\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Demo seeders are deliberately unavailable to operational MySQL databases. */
final class DemoSeederGuard
{
    private static ?Connection $active = null;

    public static function run(callable $seed): void
    {
        if (self::$active !== null || ! app()->environment(['local', 'testing'])
            || config('demo_seeding.enabled') !== true) {
            throw new RuntimeException('Demo seeding requires local/testing and explicit opt-in.');
        }

        $connection = DB::connection();
        $database = $connection->getDatabaseName();
        $path = realpath($database);
        $temporaryFile = $path !== false
            && realpath(dirname($path)) === realpath(sys_get_temp_dir())
            && preg_match('/\Aagribantay-demo-[a-zA-Z0-9_-]+\.sqlite\z/', basename($path));

        if ($connection->getDriverName() !== 'sqlite'
            || ($database !== ':memory:' && ! $temporaryFile)) {
            throw new RuntimeException('Demo seeding requires SQLite :memory: or a dedicated agribantay-demo-*.sqlite file in the system temp directory.');
        }

        $connection->transaction(function () use ($connection, $seed): void {
            // The migration ledger is schema metadata. Every other table must be empty.
            foreach ($connection->getSchemaBuilder()->getTableListing() as $table) {
                if ($table !== 'migrations' && $connection->table($table)->exists()) {
                    throw new RuntimeException('Demo seeding refused: the disposable database contains records.');
                }
            }

            self::$active = $connection;
            try {
                $seed();
            } finally {
                self::$active = null;
            }
        });
    }

    public static function assertActive(): void
    {
        if (self::$active === null || self::$active !== DB::connection()
            || ! app()->environment(['local', 'testing'])
            || config('demo_seeding.enabled') !== true) {
            throw new RuntimeException('Run demo seeders through the guarded DatabaseSeeder only.');
        }
    }
}
