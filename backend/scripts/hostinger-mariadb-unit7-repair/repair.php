<?php

declare(strict_types=1);

use AgriBantay\HostingerMariaDbUnit7Repair\RepairContract;
use AgriBantay\HostingerMariaDbUnit7Repair\RepairExecution;

/**
 * Deliberately separate from the six-unit installer. This is a one-shot,
 * signed forward repair for an otherwise complete foundation with Unit 7 absent.
 */
if (PHP_SAPI !== 'cli' || $argc !== 2 || ! is_file($argv[1])) throw new \RuntimeException('STOP_REPAIR_CLI');
$backend = realpath(dirname(__DIR__, 2));
$requestPath = realpath($argv[1]);
if (! $backend || ! $requestPath || str_contains(str_replace('\\', '/', $requestPath), '/public_html/')
    || str_starts_with(strtolower(str_replace('\\', '/', $requestPath)), strtolower(str_replace('\\', '/', $backend).'/'))) {
    throw new \RuntimeException('STOP_REPAIR_PRIVATE_REQUEST');
}

require_once $backend.'/vendor/autoload.php';
require_once __DIR__.'/RepairContract.php';
require_once __DIR__.'/RepairExecution.php';

$manifest = require __DIR__.'/release-manifest.php';
if (! preg_match('/\A[a-f0-9]{64}\z/D', (string) ($manifest['approval_key_sha256'] ?? null))) {
    throw new \RuntimeException('STOP_REPAIR_SIGNING_KEY_NOT_PINNED');
}
$sources = RepairContract::sources($backend, $manifest['files']);
$sourceDigest = RepairContract::digest($manifest['files']);
$request = RepairContract::request(file_get_contents($requestPath), $backend);
$approvalPath = RepairContract::outsideFile($request['approval_file'], $backend);
$signaturePath = RepairContract::outsideFile($request['signature_file'], $backend);
$publicKeyPath = RepairContract::outsideFile($request['public_key_file'], $backend);
$backupPath = RepairContract::outsideFile($request['backup_evidence_file'], $backend);
$maintenancePath = RepairContract::outsideFile($request['maintenance_evidence_file'], $backend);
$checkpointDir = RepairContract::outsideDirectory($request['checkpoint_dir'], $backend);
$publicKey = file_get_contents($publicKeyPath);
if (! hash_equals($manifest['approval_key_sha256'], hash('sha256', $publicKey))) throw new \RuntimeException('STOP_REPAIR_SIGNING_KEY');
$approval = RepairContract::approval(file_get_contents($approvalPath), file_get_contents($signaturePath), $publicKey, $sourceDigest);
if (! hash_equals($approval['backup_sha256'], hash_file('sha256', $backupPath))
    || ! hash_equals($approval['maintenance_evidence_sha256'], hash_file('sha256', $maintenancePath))) throw new \RuntimeException('STOP_REPAIR_EVIDENCE');
if ($approval['endpoint'] !== $request['endpoint'] || $approval['port'] !== $request['port'] || $approval['database'] !== $request['database']) {
    throw new \RuntimeException('STOP_REPAIR_APPROVED_TARGET');
}

$checkpoint = $checkpointDir.'/unit7-repair-'.$approval['nonce'].'.jsonl';
if (file_exists($checkpoint) || is_link($checkpoint)) throw new \RuntimeException('STOP_REPAIR_CHECKPOINT_EXISTS');
$pdo = null; $stream = null; $locked = false;
try {
    $ca = RepairContract::outsideFile($request['tls_ca'], $backend);
    $pdo = new \PDO('mysql:host='.$request['endpoint'].';port='.$request['port'].';dbname='.$request['database'].';charset=utf8mb4', $request['username'], $request['password'], [
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        \PDO::MYSQL_ATTR_SSL_CA => $ca, \PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true,
    ]);
    $lock = $pdo->prepare('SELECT GET_LOCK(?,0)'); $lock->execute(['agribantay:unit7-forward-repair:'.hash('sha256', $request['database'])]);
    if ((int) $lock->fetchColumn() !== 1) throw new \RuntimeException('STOP_REPAIR_LOCK');
    $locked = true; $execution = new RepairExecution; $identity = $execution->inspect($pdo, $request['endpoint'], $approval);
    $journal = $execution->journal($pdo); $before = $execution->snapshot($pdo);
    $journalHash = hash('sha256', serialize($journal)); $recordsHash = hash('sha256', serialize($before));
    $schemaHash = hash('sha256', json_encode(['trigger_definer' => $approval['trigger_definer'], 'procedure_absent' => true,
        'contract_id' => \App\Services\PoultryHouseFoundationReadiness::contractId('mariadb')], JSON_THROW_ON_ERROR));
    if (! hash_equals($approval['expected_journal_sha256'], $journalHash) || ! hash_equals($approval['expected_records_sha256'], $recordsHash)
        || ! hash_equals($approval['expected_schema_sha256'], $schemaHash)) throw new \RuntimeException('STOP_REPAIR_PRECHECKPOINT_DRIFT');
    $stream = fopen($checkpoint, 'x'); if (! $stream) throw new \RuntimeException('STOP_REPAIR_CHECKPOINT_CREATE');
    $start = ['state' => 'pre_unit7_repair_verified', 'target' => 'hostinger-mariadb', 'procedure' => RepairContract::PROCEDURE,
        'database' => $identity['database_name'], 'server_id' => (int) $identity['server_id'], 'creator' => $identity['creator'],
        'trigger_definer' => $approval['trigger_definer'], 'source_manifest_sha256' => $sourceDigest,
        'approval_sha256' => hash('sha256', RepairContract::canonicalApproval($approval)), 'journal_sha256' => $journalHash,
        'schema_sha256' => $schemaHash, 'records_sha256' => $recordsHash, 'created_at' => gmdate('c')];
    $written = fwrite($stream, json_encode($start, JSON_THROW_ON_ERROR)."\n");
    if ($written === false || ! fflush($stream)) throw new \RuntimeException('STOP_REPAIR_CHECKPOINT_WRITE');
    $connection = ['driver' => 'mysql', 'host' => $request['endpoint'], 'port' => $request['port'], 'database' => $request['database'],
        'username' => $request['username'], 'password' => $request['password'], 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true];
    $execution->createAndVerify($pdo, $before, $journal, $approval, $connection);
    $verified = ['state' => 'verified_unit7_repair', 'procedure' => RepairContract::PROCEDURE, 'database' => $identity['database_name'],
        'journal_sha256' => hash('sha256', serialize($execution->journal($pdo))), 'records_sha256' => hash('sha256', serialize($execution->snapshot($pdo))), 'verified_at' => gmdate('c')];
    if (fwrite($stream, json_encode($verified, JSON_THROW_ON_ERROR)."\n") === false || ! fflush($stream)) throw new \RuntimeException('STOP_REPAIR_CHECKPOINT_WRITE');
    echo json_encode(['passed' => true, 'checkpoint_sha256' => hash_file('sha256', $checkpoint)], JSON_THROW_ON_ERROR), PHP_EOL;
} catch (\Throwable $error) {
    if (is_resource($stream)) { fwrite($stream, json_encode(['state' => 'stopped_unknown_ddl_state', 'at' => gmdate('c')], JSON_THROW_ON_ERROR)."\n"); fflush($stream); }
    throw $error;
} finally {
    if (is_resource($stream)) fclose($stream);
    if ($locked && $pdo) { $release = $pdo->prepare('SELECT RELEASE_LOCK(?)'); $release->execute(['agribantay:unit7-forward-repair:'.hash('sha256', $request['database'])]); }
}
