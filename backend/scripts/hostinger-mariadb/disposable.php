<?php

declare(strict_types=1);

use AgriBantay\HostingerMariaDb\DisposableRunner;

// Test-only entry point: no host, port, SQL file, or production approval input.
if (PHP_SAPI !== 'cli' || $argc !== 3 || !preg_match('/\A[1-7]\z/D', $argv[2])) {
    throw new RuntimeException('STOP_DISPOSABLE_CLI');
}

require_once __DIR__.'/Contract.php';
require_once __DIR__.'/DisposableIdentity.php';
require_once __DIR__.'/UnitExecution.php';
require_once __DIR__.'/DisposableRunner.php';

(new DisposableRunner(dirname(__DIR__, 2)))->run($argv[1], (int) $argv[2]);
