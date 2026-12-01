<?php

declare(strict_types=1);

namespace AgriBantay\HostingerMariaDbUnit7Repair;

use RuntimeException;

/** Pure validation for a new checkpointed repair; it never treats it as Unit 6. */
final class RepairContract
{
    public const DATABASE = 'u485811526_db_agribantay';
    public const PROCEDURE = 'agribantay_house_safeguards_v1';
    public const VERSION = '11.8.9-MariaDB';

    /** @return list<string> */
    public static function migrations(): array
    {
        return [
            '2026_10_30_000000_create_device_assignment_events_table',
            '2026_10_31_000000_create_farm_control_documents_table',
            '2026_11_02_000000_create_poultry_house_inventory_foundation_mariadb',
            '2026_11_02_000100_add_house_context_to_device_assignment_events_mariadb',
            '2026_11_02_000200_add_house_assignment_to_sensors_mariadb',
            '2026_11_02_000300_add_house_provenance_to_monitoring_history_mariadb',
        ];
    }

    public static function digest(array $value): string
    {
        return hash('sha256', json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /** @return array<string,string> */
    public static function sources(string $backend, array $files): array
    {
        $expected = ['app/Services/PoultryHouseFoundationReadiness.php', 'app/Support/poultry-house-foundation.php',
            'scripts/hostinger-mariadb-unit7-repair/RepairContract.php',
            'scripts/hostinger-mariadb-unit7-repair/RepairExecution.php',
            'scripts/hostinger-mariadb-unit7-repair/repair.php'];
        if (array_keys($files) !== $expected) throw new RuntimeException('STOP_REPAIR_SOURCE_MANIFEST');
        $root = realpath($backend);
        if (! $root) throw new RuntimeException('STOP_REPAIR_SOURCE_ROOT');
        $out = [];
        foreach ($files as $relative => $hash) {
            $path = realpath($root.'/'.$relative);
            if (! preg_match('/\A[a-f0-9]{64}\z/D', (string) $hash) || ! $path
                || ! str_starts_with(str_replace('\\', '/', $path), str_replace('\\', '/', $root).'/')
                || ! hash_equals($hash, hash_file('sha256', $path))) throw new RuntimeException('STOP_REPAIR_SOURCE_HASH');
            $out[$relative] = $path;
        }
        return $out;
    }

    /** @return array<string,mixed> */
    public static function request(string $bytes, string $backend): array
    {
        $request = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
        $keys = ['endpoint', 'port', 'database', 'username', 'password', 'tls_ca', 'approval_file', 'signature_file',
            'public_key_file', 'backup_evidence_file', 'maintenance_evidence_file', 'checkpoint_dir'];
        if (! is_array($request) || array_keys($request) !== $keys || $request['database'] !== self::DATABASE
            || ! filter_var($request['endpoint'], FILTER_VALIDATE_IP) || ! is_int($request['port']) || $request['port'] < 1 || $request['port'] > 65535
            || ! is_string($request['username']) || $request['username'] === '' || ! is_string($request['password'])) {
            throw new RuntimeException('STOP_REPAIR_REQUEST');
        }
        foreach (array_slice($keys, 5, -1) as $key) self::outsideFile((string) $request[$key], $backend);
        self::outsideDirectory((string) $request['checkpoint_dir'], $backend);
        return $request;
    }

    public static function outsideFile(string $file, string $backend): string
    {
        $path = realpath($file); $root = realpath($backend);
        if (! $path || ! is_file($path) || ! $root || stripos(str_replace('\\', '/', $path), '/public_html/') !== false
            || str_starts_with(strtolower(str_replace('\\', '/', $path)), strtolower(str_replace('\\', '/', $root).'/'))) {
            throw new RuntimeException('STOP_REPAIR_PRIVATE_EVIDENCE');
        }
        return $path;
    }

    public static function outsideDirectory(string $directory, string $backend): string
    {
        $path = realpath($directory); $root = realpath($backend);
        if (! $path || ! is_dir($path) || ! is_writable($path) || ! $root || stripos(str_replace('\\', '/', $path), '/public_html/') !== false
            || str_starts_with(strtolower(str_replace('\\', '/', $path)), strtolower(str_replace('\\', '/', $root).'/'))) {
            throw new RuntimeException('STOP_REPAIR_CHECKPOINT_DIRECTORY');
        }
        return $path;
    }

    /** @return array<string,mixed> */
    public static function approval(string $bytes, string $signature, string $publicKey, string $sourceDigest): array
    {
        $value = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
        $keys = ['database', 'endpoint', 'port', 'server_id', 'creator', 'trigger_definer', 'version', 'source_manifest_sha256',
            'expected_journal_sha256', 'expected_schema_sha256', 'expected_records_sha256', 'backup_sha256',
            'maintenance_evidence_sha256', 'not_before', 'expires_at', 'nonce'];
        if (! is_array($value) || array_keys($value) !== $keys || $value['database'] !== self::DATABASE
            || ! filter_var($value['endpoint'], FILTER_VALIDATE_IP) || ! is_int($value['port']) || $value['port'] < 1 || $value['port'] > 65535
            || ! preg_match('/\A(?:5\.5\.5-)?11\.8\.9-MariaDB(?:[-+].*)?\z/iD', (string) $value['version'])
            || ! hash_equals($sourceDigest, (string) $value['source_manifest_sha256'])
            || ! preg_match('/\A[^\s@]+@[^\s@]+\z/D', (string) $value['creator']) || $value['creator'] !== $value['trigger_definer']
            || ! is_int($value['server_id']) || $value['server_id'] < 1 || ! is_int($value['not_before']) || ! is_int($value['expires_at'])
            || $value['not_before'] > time() || $value['expires_at'] < time() || $value['expires_at'] - $value['not_before'] > 3600
            || ! preg_match('/\A[a-f0-9]{64}\z/D', (string) $value['expected_journal_sha256'])
            || ! preg_match('/\A[a-f0-9]{64}\z/D', (string) $value['expected_schema_sha256'])
            || ! preg_match('/\A[a-f0-9]{64}\z/D', (string) $value['expected_records_sha256'])
            || ! preg_match('/\A[a-f0-9]{64}\z/D', (string) $value['backup_sha256'])
            || ! preg_match('/\A[a-f0-9]{64}\z/D', (string) $value['maintenance_evidence_sha256'])
            || ! preg_match('/\A[a-f0-9]{32}\z/D', (string) $value['nonce'])) throw new RuntimeException('STOP_REPAIR_APPROVAL');
        $decoded = base64_decode(trim($signature), true);
        if ($decoded === false || openssl_verify(self::canonicalApproval($value), $decoded, $publicKey, OPENSSL_ALGO_SHA256) !== 1) {
            throw new RuntimeException('STOP_REPAIR_SIGNATURE');
        }
        return $value;
    }

    public static function canonicalApproval(array $approval): string
    {
        return json_encode($approval, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public static function identity(array $actual, array $approval): void
    {
        foreach (['database', 'endpoint', 'port', 'server_id', 'creator', 'version'] as $field) {
            if (($actual[$field] ?? null) !== $approval[$field]) throw new RuntimeException('STOP_REPAIR_IDENTITY');
        }
    }
}
