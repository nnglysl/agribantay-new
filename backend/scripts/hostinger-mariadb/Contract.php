<?php

namespace AgriBantay\HostingerMariaDb;

use RuntimeException;

/** Pure, database-free validation of the signed one-unit installation contract. */
final class Contract
{
    public const DATABASE = 'u485811526_db_agribantay';
    public const VERSION = '11.8.9-MariaDB';

    public static function units(): array
    {
        return [
            'database/migrations/2026_10_30_000000_create_device_assignment_events_table.php',
            'database/migrations/2026_10_31_000000_create_farm_control_documents_table.php',
            'database/compatibility/poultry-house-mariadb/2026_11_02_000000_create_poultry_house_inventory_foundation_mariadb.php',
            'database/compatibility/poultry-house-mariadb/2026_11_02_000100_add_house_context_to_device_assignment_events_mariadb.php',
            'database/compatibility/poultry-house-mariadb/2026_11_02_000200_add_house_assignment_to_sensors_mariadb.php',
            'database/compatibility/poultry-house-mariadb/2026_11_02_000300_add_house_provenance_to_monitoring_history_mariadb.php',
        ];
    }

    public static function name(int $unit): string
    {
        if ($unit < 1 || $unit > 7) {
            throw new RuntimeException('STOP_UNIT');
        }
        return $unit === 7 ? 'agribantay_house_safeguards_v1' : basename(self::units()[$unit - 1], '.php');
    }

    public static function verifySources(string $backend, array $manifest): array
    {
        $expected = [...self::units(), 'database/compatibility/poultry-house-mariadb/MariaDbPoultryHouseSchema.php',
            'app/Services/PoultryHouseFoundationReadiness.php', 'app/Support/poultry-house-foundation.php',
            'scripts/hostinger-mariadb/UnitExecution.php', 'scripts/hostinger-mariadb/DisposableIdentity.php',
            'scripts/hostinger-mariadb/DisposableRunner.php', 'scripts/hostinger-mariadb/Contract.php'];
        if (array_keys($manifest) !== $expected) {
            throw new RuntimeException('STOP_SOURCE_MANIFEST');
        }
        $root = realpath($backend);
        if (!$root) {
            throw new RuntimeException('STOP_SOURCE_ROOT');
        }
        $paths = [];
        foreach ($manifest as $relative => $digest) {
            $path = realpath($root.'/'.$relative);
            if (!preg_match('/\A[a-f0-9]{64}\z/D', $digest) || !$path || !str_starts_with(str_replace('\\', '/', $path), str_replace('\\', '/', $root).'/')
                || !hash_equals($digest, hash_file('sha256', $path))) {
                throw new RuntimeException('STOP_SOURCE_HASH: '.$relative);
            }
            $paths[$relative] = $path;
        }
        return $paths;
    }

    public static function verifyApproval(array $approval, string $signature, string $publicKeyPem, int $unit, string $manifestDigest, string $priorCheckpointDigest): void
    {
        $keys = ['database', 'endpoint', 'port', 'server_id', 'current_user', 'definer', 'version', 'unit', 'source_manifest_sha256',
            'prior_checkpoint_sha256', 'expected_journal_sha256', 'backup_sha256', 'maintenance_evidence_sha256', 'not_before', 'expires_at', 'nonce'];
        if (array_keys($approval) !== $keys || $approval['database'] !== self::DATABASE || $approval['unit'] !== $unit
            || !preg_match('/\A(?:5\.5\.5-)?11\.8\.9-MariaDB(?:[-+].*)?\z/iD', (string) $approval['version'])
            || !hash_equals($manifestDigest, (string) $approval['source_manifest_sha256'])
            || !hash_equals($priorCheckpointDigest, (string) $approval['prior_checkpoint_sha256'])
            || !preg_match('/\A[a-f0-9]{64}\z/D', (string) $approval['expected_journal_sha256'])
            || !preg_match('/\A[a-f0-9]{64}\z/D', (string) $approval['backup_sha256'])
            || !preg_match('/\A[a-f0-9]{64}\z/D', (string) $approval['maintenance_evidence_sha256'])
            || !preg_match('/\A[a-f0-9]{32}\z/D', (string) $approval['nonce'])
            || !filter_var($approval['endpoint'], FILTER_VALIDATE_IP)
            || !is_int($approval['port']) || $approval['port'] < 1 || $approval['port'] > 65535
            || !preg_match('/\A[^\s@]+@[^\s@]+\z/D', (string) $approval['current_user'])
            || $approval['current_user'] !== $approval['definer']
            || !is_int($approval['server_id']) || $approval['server_id'] < 1
            || !is_int($approval['not_before']) || !is_int($approval['expires_at'])
            || $approval['not_before'] > time() || $approval['expires_at'] < time()
            || $approval['expires_at'] - $approval['not_before'] > 3600) {
            throw new RuntimeException('STOP_APPROVAL_CONTRACT');
        }
        $bytes = json_encode($approval, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $decoded = base64_decode($signature, true);
        if ($decoded === false || openssl_verify($bytes, $decoded, $publicKeyPem, OPENSSL_ALGO_SHA256) !== 1) {
            throw new RuntimeException('STOP_APPROVAL_SIGNATURE');
        }
    }

    public static function checkIdentity(array $actual, array $approval): void
    {
        foreach (['database', 'endpoint', 'port', 'server_id', 'current_user', 'version'] as $field) {
            if (($actual[$field] ?? null) !== $approval[$field]) {
                throw new RuntimeException('STOP_DATABASE_IDENTITY');
            }
        }
    }

    public static function expectedHistory(array $rows, int $unit): void
    {
        $names = array_column($rows, 'migration');
        $own = array_map(static fn ($i) => self::name($i), range(1, 6));
        $mysql = ['2026_11_01_000000_create_poultry_house_inventory_foundation', '2026_11_01_000100_add_house_context_to_device_assignment_events',
            '2026_11_01_000200_add_house_assignment_to_sensors', '2026_11_01_000300_add_house_provenance_to_monitoring_history'];
        $optional = '2026_10_10_120000_add_ammonia_adc_mv_to_sensor_readings_table';
        if (array_intersect($names, [...$mysql, $optional]) || count(array_intersect($names, $own)) !== $unit - 1
            || array_values(array_intersect($names, $own)) !== array_slice($own, 0, $unit - 1)) {
            throw new RuntimeException('STOP_MIGRATION_HISTORY');
        }
        foreach ($own as $i => $name) {
            if (count(array_filter($names, static fn ($row) => $row === $name)) !== ($i < $unit - 1 ? 1 : 0)) {
                throw new RuntimeException('STOP_MIGRATION_HISTORY');
            }
        }
        if (count(array_filter($names, static fn ($name) => $name === '2026_08_20_112105_add_safe_readings_count_to_alert_history_table')) !== 2) {
            throw new RuntimeException('STOP_HISTORICAL_DUPLICATE');
        }
    }
}
