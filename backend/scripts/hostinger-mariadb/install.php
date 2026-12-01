<?php

declare(strict_types=1);

// Dedicated CLI entry point. Each invocation may execute exactly one approved unit.
if (PHP_SAPI !== 'cli' || $argc !== 2 || !is_file($argv[1])) {
    throw new RuntimeException('STOP_CLI_REQUEST');
}
$requestPath = realpath($argv[1]);
$backendPath = realpath(dirname(__DIR__, 2));
if (!$requestPath || !$backendPath || stripos(str_replace('\\', '/', $requestPath), '/public_html/') !== false
    || str_starts_with(strtolower(str_replace('\\', '/', $requestPath)), strtolower(str_replace('\\', '/', $backendPath).'/'))) {
    throw new RuntimeException('STOP_PRIVATE_REQUEST_PATH');
}

require_once __DIR__.'/Contract.php';
require_once __DIR__.'/Authority.php';
require_once __DIR__.'/UnitExecution.php';
require_once __DIR__.'/Installer.php';

$request = json_decode(file_get_contents($requestPath), true, 512, JSON_THROW_ON_ERROR);
(new \AgriBantay\HostingerMariaDb\Installer(dirname(__DIR__, 2)))->run($request);
