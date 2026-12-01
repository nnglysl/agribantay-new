<?php

namespace App\Support;

use RuntimeException;

/** Selects migration paths before any migration discovery or DDL can occur. */
final class EngineSpecificMigrationPlan
{
    public const MYSQL8_PATH = 'database/migrations/mysql8-poultry-house';
    public const MARIADB_PATH = 'database/migrations/mariadb-poultry-house';

    /** @return list<string> Absolute paths allowed for this engine. */
    public static function paths(string $basePath, string $driver, string $version): array
    {
        $common = $basePath.'/database/migrations';
        if ($driver !== 'mysql' || ! is_dir($common)) {
            throw new RuntimeException('STOP_MIGRATION_ENGINE: unsupported database engine.');
        }

        if (preg_match('/\A(?:5\.5\.5-)?11\.8\.9-MariaDB(?:[-+].*)?\z/i', $version)) {
            $mariadb = $basePath.'/'.self::MARIADB_PATH;
            if (! is_dir($mariadb)) {
                throw new RuntimeException('STOP_MIGRATION_PATH');
            }

            return [$common, $mariadb];
        }

        if (! preg_match('/\A(?:5\.5\.5-)?8\./', $version)) {
            throw new RuntimeException('STOP_MIGRATION_ENGINE: unsupported database version.');
        }

        $mysql8 = $basePath.'/'.self::MYSQL8_PATH;
        if (! is_dir($mysql8)) {
            throw new RuntimeException('STOP_MIGRATION_PATH');
        }

        return [$common, $mysql8];
    }
}
