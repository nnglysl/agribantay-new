<?php

namespace AgriBantay\HostingerMariaDb;

use PDO;
use RuntimeException;
use Throwable;

final class Installer
{
    public function __construct(private string $backend) {}

    public function run(array $request): void
    {
        if (PHP_SAPI !== 'cli') {
            throw new RuntimeException('STOP_CLI_ONLY');
        }
        $required = ['unit', 'endpoint', 'port', 'database', 'username', 'password', 'tls_ca', 'approval_file',
            'signature_file', 'public_key_file', 'backup_evidence_file', 'maintenance_evidence_file', 'checkpoint_dir'];
        if (array_keys($request) !== $required || !is_int($request['unit']) || $request['unit'] < 1 || $request['unit'] > 7
            || $request['database'] !== Contract::DATABASE || !filter_var($request['endpoint'], FILTER_VALIDATE_IP)
            || !is_int($request['port']) || $request['port'] < 1 || $request['port'] > 65535
            || $request['username'] === '' || !is_string($request['password'])) {
            throw new RuntimeException('STOP_REQUEST_CONTRACT');
        }
        $manifest = require __DIR__.'/release-manifest.php';
        if (!preg_match('/\A[a-f0-9]{64}\z/D', (string) $manifest['approval_key_sha256'])) {
            throw new RuntimeException('STOP_SIGNING_KEY_NOT_PINNED');
        }
        $paths = Contract::verifySources($this->backend, $manifest['files']);
        $sourceDigest = hash('sha256', json_encode($manifest['files'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $key = $this->readOutsideWeb($request['public_key_file']);
        if (!hash_equals($manifest['approval_key_sha256'], hash('sha256', $key))) {
            throw new RuntimeException('STOP_SIGNING_KEY_MISMATCH');
        }
        $unit = $request['unit'];
        $directory = realpath($request['checkpoint_dir']);
        if (!$directory || !is_dir($directory) || !is_writable($directory) || stripos(str_replace('\\', '/', $directory), '/public_html/') !== false
            || str_starts_with(strtolower(str_replace('\\', '/', $directory)), strtolower(str_replace('\\', '/', realpath($this->backend).'/')))) {
            throw new RuntimeException('STOP_CHECKPOINT_DIRECTORY');
        }
        $previous = $directory.'/unit-'.($unit - 1).'.json';
        $checkpoint = $directory.'/unit-'.$unit.'.json';
        if (file_exists($checkpoint) || is_link($checkpoint)) {
            throw new RuntimeException('STOP_CHECKPOINT_EXISTS');
        }
        $priorDigest = str_repeat('0', 64);
        if ($unit > 1) {
            $bytes = $this->readOutsideWeb($previous);
            $lines = array_values(array_filter(explode("\n", trim($bytes)), 'strlen'));
            $prior = json_decode(end($lines), true, 512, JSON_THROW_ON_ERROR);
            if (($prior['state'] ?? '') !== 'verified' || ($prior['unit'] ?? null) !== $unit - 1
                || ($prior['database'] ?? '') !== $request['database']) {
                throw new RuntimeException('STOP_PRIOR_CHECKPOINT');
            }
            $priorDigest = hash('sha256', $bytes);
        }
        $approval = json_decode($this->readOutsideWeb($request['approval_file']), true, 512, JSON_THROW_ON_ERROR);
        $signature = trim($this->readOutsideWeb($request['signature_file']));
        Contract::verifyApproval($approval, $signature, $key, $unit, $sourceDigest, $priorDigest);
        if ($approval['endpoint'] !== $request['endpoint'] || $approval['port'] !== $request['port'] || $approval['database'] !== $request['database']) {
            throw new RuntimeException('STOP_APPROVED_ENDPOINT');
        }
        foreach (['backup_evidence_file' => 'backup_sha256', 'maintenance_evidence_file' => 'maintenance_evidence_sha256'] as $file => $digest) {
            if (!hash_equals($approval[$digest], hash('sha256', $this->readOutsideWeb($request[$file])))) {
                throw new RuntimeException('STOP_EVIDENCE_HASH');
            }
        }
        $ca = realpath($request['tls_ca']);
        if (!$ca || !is_file($ca)) {
            throw new RuntimeException('STOP_TLS_CA');
        }
        require_once $this->backend.'/vendor/autoload.php';
        $pdo = new PDO('mysql:host='.$request['endpoint'].';port='.$request['port'].';dbname='.$request['database'].';charset=utf8mb4',
            $request['username'], $request['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::MYSQL_ATTR_SSL_CA => $ca,
                PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true]);
        $identity = $pdo->query('SELECT DATABASE() database_name, VERSION() version, CURRENT_USER() account, @@server_id server_id, @@port port, @@foreign_key_checks fk, @@check_constraint_checks checks_enabled, @@innodb_strict_mode innodb_strict, @@autocommit autocommit_enabled, @@SESSION.sql_mode modes')->fetch();
        $actual = ['database' => $identity['database_name'], 'endpoint' => $request['endpoint'], 'port' => (int) $identity['port'], 'server_id' => (int) $identity['server_id'],
            'current_user' => $identity['account'], 'version' => $identity['version']];
        Contract::checkIdentity($actual, $approval);
        $grants = $pdo->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
        $schemaPattern = '/\bGRANT ALL PRIVILEGES ON `?'.preg_quote(Contract::DATABASE, '/').'`?\.\* TO\b/i';
        if (!array_filter($grants, static fn ($grant) => (bool) preg_match($schemaPattern, $grant))) {
            throw new RuntimeException('STOP_REQUIRED_SCHEMA_GRANT');
        }
        if ((int) $identity['port'] !== $request['port'] || (int) $identity['fk'] !== 1 || (int) $identity['checks_enabled'] !== 1
            || (int) $identity['innodb_strict'] !== 1 || (int) $identity['autocommit_enabled'] !== 1
            || !str_contains($identity['modes'], 'STRICT_TRANS_TABLES') || str_contains($identity['modes'], 'ORACLE')) {
            throw new RuntimeException('STOP_ENGINE_OR_ENFORCEMENT');
        }
        $lockName = 'agribantay-hostinger-house-'.hash('sha256', $request['database']);
        $lock = $pdo->prepare('SELECT GET_LOCK(?,0)');
        $lock->execute([$lockName]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new RuntimeException('STOP_INSTALL_LOCK');
        }
        $stream = null;
        $execution = new UnitExecution;
        try {
            $journal = UnitExecution::journal($pdo);
            Contract::expectedHistory($journal, $unit);
            if (!hash_equals($approval['expected_journal_sha256'], hash('sha256', serialize($journal)))) {
                throw new RuntimeException('STOP_APPROVED_JOURNAL');
            }
            $execution->preflight($pdo, $unit);
            if ($unit > 1) $execution->verifyUnit($pdo, $unit - 1, $approval['definer']);
            $baseline = $execution->snapshot($pdo);
            $stream = fopen($checkpoint, 'x');
            if (!$stream) {
                throw new RuntimeException('STOP_CHECKPOINT_CREATE');
            }
            UnitExecution::checkpoint($stream, ['state' => 'starting', 'unit' => $unit, 'database' => $request['database'],
                'nonce' => $approval['nonce'], 'source_manifest_sha256' => $sourceDigest, 'prior_checkpoint_sha256' => $priorDigest,
                'journal_sha256' => hash('sha256', serialize($journal)), 'baseline_sha256' => hash('sha256', serialize($baseline))]);
            Contract::verifySources($this->backend, $manifest['files']);
            $connectionConfig = ['driver' => 'mysql', 'host' => $request['endpoint'], 'port' => $request['port'],
                'database' => $request['database'], 'username' => $request['username'], 'password' => $request['password'],
                'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true];
            $execution->execute($pdo, $unit, $paths, $journal, $baseline, $approval['definer'], $connectionConfig,
                $unit >= 3 && $unit <= 6 ? static fn () => Authority::activate($actual, $approval, $signature, $key, $sourceDigest, $priorDigest) : null,
                static fn () => Authority::clear());
            UnitExecution::checkpoint($stream, ['state' => 'verified', 'unit' => $unit, 'database' => $request['database'],
                'nonce' => $approval['nonce'], 'journal_sha256' => hash('sha256', serialize(UnitExecution::journal($pdo))),
                'baseline_sha256' => hash('sha256', serialize($baseline))]);
        } catch (Throwable $error) {
            Authority::clear();
            if (is_resource($stream)) {
                UnitExecution::checkpoint($stream, ['state' => 'stopped_unknown_partial_ddl', 'unit' => $unit, 'database' => $request['database']]);
            }
            throw $error;
        } finally {
            Authority::clear();
            if (is_resource($stream)) fclose($stream);
            $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lockName]);
        }
    }

    private function readOutsideWeb(string $path): string
    {
        $real = realpath($path);
        $root = realpath($this->backend);
        if (!$real || !$root || !is_file($real) || stripos(str_replace('\\', '/', $real), '/public_html/') !== false
            || str_starts_with(strtolower(str_replace('\\', '/', $real)), strtolower(str_replace('\\', '/', $root).'/'))) {
            throw new RuntimeException('STOP_EXTERNAL_EVIDENCE_PATH');
        }
        return file_get_contents($real);
    }

}
