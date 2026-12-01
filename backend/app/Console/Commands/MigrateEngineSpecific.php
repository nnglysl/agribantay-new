<?php

namespace App\Console\Commands;

use App\Console\BlockedGenericMigrateCommand;
use App\Support\EngineSpecificMigrationPlan;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** The only command that may discover the engine-specific poultry-house migrations. */
final class MigrateEngineSpecific extends Command
{
    protected $signature = 'agribantay:migrate-engine
        {--force : Run in production}
        {--pretend : Print SQL without executing it}
        {--step : Run each migration in its own batch}';

    protected $description = 'Run common plus the verified MySQL 8 or MariaDB migration path';

    public function handle(): int
    {
        $connection = DB::connection();
        $version = (string) ($connection->selectOne('SELECT VERSION() AS version')->version ?? '');

        try {
            $paths = EngineSpecificMigrationPlan::paths(base_path(), $connection->getDriverName(), $version);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        return BlockedGenericMigrateCommand::whileEngineSpecific(fn (): int => $this->call('migrate', [
            '--path' => $paths,
            '--realpath' => true,
            '--force' => (bool) $this->option('force'),
            '--pretend' => (bool) $this->option('pretend'),
            '--step' => (bool) $this->option('step'),
        ]));
    }
}
