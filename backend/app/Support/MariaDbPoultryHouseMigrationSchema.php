<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Fail-closed preconditions for the MariaDB-only forward poultry-house path. */
final class MariaDbPoultryHouseMigrationSchema
{
    public static function requireBaseline(): void
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'mysql') {
            throw new RuntimeException('STOP_MARIADB_BASELINE');
        }

        $identity = DB::selectOne('SELECT VERSION() AS version, @@foreign_key_checks AS fk_checks, @@check_constraint_checks AS check_checks, @@SESSION.sql_mode AS modes');
        if (! $identity || ! preg_match('/\A(?:5\.5\.5-)?11\.8\.9-MariaDB(?:[-+].*)?\z/i', (string) $identity->version)
            || (int) $identity->fk_checks !== 1 || (int) $identity->check_checks !== 1
            || ! str_contains((string) $identity->modes, 'STRICT_TRANS_TABLES') || str_contains((string) $identity->modes, 'ORACLE')) {
            throw new RuntimeException('STOP_MARIADB_BASELINE');
        }

        foreach (['users', 'farms', 'sensors', 'sensor_readings', 'alert_history', 'device_assignment_events'] as $table) {
            $metadata = DB::selectOne('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]);
            $id = DB::selectOne('SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_KEY, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, 'id']);
            if (! $metadata || $metadata->ENGINE !== 'InnoDB' || ! $id
                || ! preg_match('/\Abigint(?:\(20\))? unsigned\z/i', (string) $id->COLUMN_TYPE)
                || $id->IS_NULLABLE !== 'NO' || $id->COLUMN_KEY !== 'PRI' || ! str_contains((string) $id->EXTRA, 'auto_increment')) {
                throw new RuntimeException('STOP_MARIADB_BASELINE');
            }
        }
    }

    public static function absentColumns(string $table, array $columns): void
    {
        foreach ($columns as $column) {
            if (Schema::hasColumn($table, $column)) {
                throw new RuntimeException('STOP_MARIADB_PARTIAL_INSTALL');
            }
        }
    }

    public static function forwardOnly(): never
    {
        throw new RuntimeException('STOP_MARIADB_FORWARD_ONLY');
    }
}
