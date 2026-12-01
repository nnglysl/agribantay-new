<?php

namespace AgriBantay\HostingerMariaDb;

use RuntimeException;

/** Pure checks first; the test entry point performs read-only server checks next. */
final class DisposableIdentity
{
    public const HOST = '127.0.0.1';
    public static function configuration(array $fixture, string $manifestPath, int $now): array
    {
        $keys = ['database', 'token', 'username', 'password', 'datadir', 'checkpoint_dir', 'port', 'created_at'];
        if (array_keys($fixture) !== $keys
            || !preg_match('/\Aagribantay_house_phase8_[a-f0-9]{12}\z/D', (string) ($fixture['database'] ?? ''))
            || !preg_match('/\A[a-f0-9]{64}\z/D', (string) ($fixture['token'] ?? ''))
            || !preg_match('/\Ap3m_[a-f0-9]{12}\z/D', (string) ($fixture['username'] ?? ''))
            || !is_string($fixture['password']) || strlen($fixture['password']) < 24
            || !is_string($fixture['datadir']) || !is_string($fixture['checkpoint_dir'])
            || !is_int($fixture['port']) || $fixture['port'] < 3307 || $fixture['port'] > 3399
            || !is_int($fixture['created_at']) || $fixture['created_at'] > $now || $now - $fixture['created_at'] > 86400) {
            throw new RuntimeException('STOP_DISPOSABLE_CONFIG');
        }
        $manifest = realpath($manifestPath);
        $temporary = realpath(sys_get_temp_dir());
        $environment = $manifest ? realpath(dirname($manifest)) : false;
        $environments = $environment ? realpath(dirname($environment)) : false;
        $root = $environments ? realpath(dirname($environments)) : false;
        $data = realpath($fixture['datadir']);
        $checkpoints = realpath($fixture['checkpoint_dir']);
        $normal = static fn ($path) => strtolower(str_replace('\\', '/', $path));
        if (!$manifest || !$temporary || !$environment || !$environments || !$root || !$data || !$checkpoints
            || basename($manifest) !== 'fixture.json' || basename($environment) !== $fixture['database']
            || basename($environments) !== 'environments'
            || !str_starts_with($normal($root), $normal($temporary).'/agribantay-phase104-mariadb-')
            || is_link($root.'/data') || is_link($environment.'/checkpoints')
            || $normal($data) !== $normal($root.'/data') || $normal($checkpoints) !== $normal($environment.'/checkpoints')
            || !is_dir($checkpoints) || !is_writable($checkpoints)) {
            throw new RuntimeException('STOP_DISPOSABLE_PATH');
        }
        return ['database' => $fixture['database'], 'token' => $fixture['token'], 'username' => $fixture['username'],
            'password' => $fixture['password'], 'datadir' => $data, 'checkpoint_dir' => $checkpoints,
            'port' => $fixture['port']];
    }

    public static function server(array $actual, array $fixture): void
    {
        if (($actual['database_name'] ?? null) !== $fixture['database']
            || !preg_match('/\A(?:5\.5\.5-)?11\.8\.9-MariaDB(?:[-+].*)?\z/iD', (string) ($actual['version'] ?? ''))
            || (int) ($actual['port'] ?? 0) !== $fixture['port'] || ($actual['bind_address'] ?? null) !== self::HOST
            || !isset($actual['datadir']) || realpath($actual['datadir']) !== $fixture['datadir']
            || ($actual['account'] ?? null) !== $fixture['username'].'@127.0.0.1'
            || (int) ($actual['server_id'] ?? 0) < 1
            || (int) ($actual['fk_checks'] ?? 0) !== 1 || (int) ($actual['check_checks'] ?? 0) !== 1
            || (int) ($actual['innodb_strict'] ?? 0) !== 1 || (int) ($actual['autocommit_enabled'] ?? 0) !== 1
            || !str_contains((string) ($actual['modes'] ?? ''), 'STRICT_TRANS_TABLES')
            || str_contains((string) ($actual['modes'] ?? ''), 'ORACLE')) {
            throw new RuntimeException('STOP_DISPOSABLE_SERVER');
        }
    }

    public static function ownership(array $rows, string $token, int $createdAt, int $now): void
    {
        if (count($rows) !== 1 || ($rows[0]['token_sha256'] ?? null) !== hash('sha256', $token)
            || (int) ($rows[0]['created_at_epoch'] ?? 0) !== $createdAt
            || $createdAt > $now || $now - $createdAt > 86400) {
            throw new RuntimeException('STOP_DISPOSABLE_OWNERSHIP');
        }
    }

    public static function grants(array $grants, string $database): void
    {
        $scope = '/\bGRANT ALL PRIVILEGES ON `?'.preg_quote($database, '/').'`?\.\* TO\b/i';
        $all = array_filter($grants, static fn ($grant) => (bool) preg_match($scope, $grant));
        if (count($all) !== 1 || count($grants) !== 2
            || !array_filter($grants, static fn ($grant) => (bool) preg_match('/\bGRANT USAGE ON \*\.\* TO\b/i', $grant))) {
            throw new RuntimeException('STOP_DISPOSABLE_GRANTS');
        }
    }

    public static function priorCheckpoint(string $bytes, int $unit, string $database, string $journalDigest,
        string $ownershipDigest, string $datadirDigest, string $sourceDigest): void
    {
        $lines = array_values(array_filter(explode("\n", trim($bytes)), 'strlen'));
        if (count($lines) !== 2) throw new RuntimeException('STOP_DISPOSABLE_CHECKPOINT');
        $start = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
        $end = json_decode($lines[1], true, 512, JSON_THROW_ON_ERROR);
        if (($start['state'] ?? null) !== 'starting' || ($end['state'] ?? null) !== 'verified'
            || ($start['target'] ?? null) !== 'disposable' || ($end['target'] ?? null) !== 'disposable'
            || ($start['unit'] ?? null) !== $unit - 1 || ($end['unit'] ?? null) !== $unit - 1
            || ($start['database'] ?? null) !== $database || ($end['database'] ?? null) !== $database
            || ($start['ownership_sha256'] ?? null) !== $ownershipDigest
            || ($start['datadir_sha256'] ?? null) !== $datadirDigest
            || ($start['source_manifest_sha256'] ?? null) !== $sourceDigest
            || ($end['journal_sha256'] ?? null) !== $journalDigest) {
            throw new RuntimeException('STOP_DISPOSABLE_CHECKPOINT');
        }
    }

    /** Pure validation for an immutable failed-checkpoint recovery sidecar. */
    public static function recoveredPriorCheckpoint(string $failedBytes, string $recoveryBytes, int $unit,
        string $database, string $journalDigest, string $ownershipDigest, string $datadirDigest, string $sourceDigest,
        string $schemaDigest, int $now): void
    {
        $lines = array_values(array_filter(explode("\n", trim($failedBytes)), 'strlen'));
        if (count($lines) !== 2) throw new RuntimeException('STOP_DISPOSABLE_RECOVERY');
        try {
            $start = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
            $failed = json_decode($lines[1], true, 512, JSON_THROW_ON_ERROR);
            $recovery = json_decode($recoveryBytes, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RuntimeException('STOP_DISPOSABLE_RECOVERY');
        }
        $keys = ['state','failed_checkpoint_sha256','unit','database','ownership_sha256','datadir_sha256','source_manifest_sha256','journal_sha256','schema_sha256','verified_at'];
        $digests = [$journalDigest, $ownershipDigest, $datadirDigest, $sourceDigest, $schemaDigest];
        if (!is_array($start) || !is_array($failed) || !is_array($recovery) || array_keys($recovery) !== $keys
            || array_filter($digests, static fn ($digest) => !is_string($digest) || !preg_match('/\A[a-f0-9]{64}\z/D', $digest))
            || ($start['state'] ?? null) !== 'starting' || ($failed['state'] ?? null) !== 'stopped_unknown_partial_ddl'
            || ($start['target'] ?? null) !== 'disposable'
            || ($start['unit'] ?? null) !== $unit - 1 || ($failed['unit'] ?? null) !== $unit - 1
            || ($start['database'] ?? null) !== $database || ($failed['database'] ?? null) !== $database
            || ($start['ownership_sha256'] ?? null) !== $ownershipDigest
            || ($start['datadir_sha256'] ?? null) !== $datadirDigest
            || ($start['source_manifest_sha256'] ?? null) !== $sourceDigest
            || $recovery['state'] !== 'verified_recovery'
            || $recovery['failed_checkpoint_sha256'] !== hash('sha256', $failedBytes)
            || $recovery['unit'] !== $unit - 1 || $recovery['database'] !== $database
            || $recovery['ownership_sha256'] !== $ownershipDigest || $recovery['datadir_sha256'] !== $datadirDigest
            || $recovery['source_manifest_sha256'] !== $sourceDigest || $recovery['journal_sha256'] !== $journalDigest
            || $recovery['schema_sha256'] !== $schemaDigest || !is_int($recovery['verified_at'])
            || $recovery['verified_at'] > $now || $now - $recovery['verified_at'] > 3600) {
            throw new RuntimeException('STOP_DISPOSABLE_RECOVERY');
        }
    }
}
