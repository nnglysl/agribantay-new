<?php

namespace Tests\Unit;

use App\Console\BlockedGenericMigrateCommand;
use App\Support\EngineSpecificMigrationPlan;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class EngineSpecificMigrationPlanTest extends TestCase
{
    public function test_mysql_eight_selects_common_and_mysql_only_paths(): void
    {
        $paths = EngineSpecificMigrationPlan::paths(dirname(__DIR__, 2), 'mysql', '8.0.36');

        self::assertSame([
            dirname(__DIR__, 2).'/database/migrations',
            dirname(__DIR__, 2).'/database/migrations/mysql8-poultry-house',
        ], $paths);
    }

    public function test_mariadb_and_other_drivers_fail_before_path_selection(): void
    {
        $paths = EngineSpecificMigrationPlan::paths(dirname(__DIR__, 2), 'mysql', '11.8.9-MariaDB-log');
        self::assertSame([
            dirname(__DIR__, 2).'/database/migrations',
            dirname(__DIR__, 2).'/database/migrations/mariadb-poultry-house',
        ], $paths);

        foreach ([['mysql', '11.8.10-MariaDB'], ['pgsql', '16.0'], ['mysql', '5.7.44']] as [$driver, $version]) {
            try {
                EngineSpecificMigrationPlan::paths(dirname(__DIR__, 2), $driver, $version);
                self::fail('unsupported engine accepted');
            } catch (RuntimeException $exception) {
                self::assertStringStartsWith('STOP_MIGRATION_ENGINE', $exception->getMessage());
            }
        }
    }

    public function test_optional_ammonia_voltage_migration_is_not_discoverable_by_either_engine(): void
    {
        foreach ([
            EngineSpecificMigrationPlan::paths(dirname(__DIR__, 2), 'mysql', '8.0.36'),
            EngineSpecificMigrationPlan::paths(dirname(__DIR__, 2), 'mysql', '11.8.9-MariaDB-log'),
        ] as $paths) {
            $migrations = array_map('basename', glob($paths[0].'/*_*.php'));

            self::assertNotContains(
                '2026_10_10_120000_add_ammonia_adc_mv_to_sensor_readings_table.php',
                $migrations
            );
        }
    }

    public function test_engine_specific_guard_is_scoped_and_resets_afterward(): void
    {
        self::assertSame('delegated', BlockedGenericMigrateCommand::whileEngineSpecific(static fn (): string => 'delegated'));
        self::assertSame('second invocation', BlockedGenericMigrateCommand::whileEngineSpecific(static fn (): string => 'second invocation'));
    }
}
