<?php

namespace App\Console;

use Closure;
use Illuminate\Database\Console\Migrations\MigrateCommand;

/** Prevents the default command from discovering only part of an engine-specific release. */
final class BlockedGenericMigrateCommand extends MigrateCommand
{
    private static bool $engineSpecificInvocation = false;

    protected $description = 'Disabled; use agribantay:migrate-engine instead';

    /** @template T @param Closure(): T $callback @return T */
    public static function whileEngineSpecific(Closure $callback): mixed
    {
        if (self::$engineSpecificInvocation) {
            throw new \LogicException('Nested engine-specific migration invocation is not permitted.');
        }

        self::$engineSpecificInvocation = true;
        try {
            return $callback();
        } finally {
            self::$engineSpecificInvocation = false;
        }
    }

    public function handle(): int
    {
        if (self::$engineSpecificInvocation) {
            return parent::handle();
        }

        $this->error('Generic "php artisan migrate" is disabled for AGRIBANTAY. Use "php artisan agribantay:migrate-engine".');

        return self::FAILURE;
    }
}
