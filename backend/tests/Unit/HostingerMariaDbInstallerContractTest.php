<?php

namespace Tests\Unit;

use AgriBantay\HostingerMariaDb\Contract;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__, 2).'/scripts/hostinger-mariadb/Contract.php';

/** Pure contract tests: no application bootstrap, PDO, SQL, or migration loading. */
final class HostingerMariaDbInstallerContractTest extends TestCase
{
    private function approval(int $unit, string $manifest, string $prior): array
    {
        return ['database' => Contract::DATABASE, 'endpoint' => '203.0.113.10', 'port' => 3306,
            'server_id' => 99, 'current_user' => 'creator@host', 'definer' => 'creator@host',
            'version' => Contract::VERSION, 'unit' => $unit, 'source_manifest_sha256' => $manifest,
            'prior_checkpoint_sha256' => $prior, 'expected_journal_sha256' => str_repeat('d', 64), 'backup_sha256' => str_repeat('a', 64),
            'maintenance_evidence_sha256' => str_repeat('b', 64), 'not_before' => time() - 10,
            'expires_at' => time() + 100, 'nonce' => str_repeat('c', 32)];
    }

    public function test_exact_seven_unit_contract_and_source_hashes(): void
    {
        self::assertCount(6, Contract::units());
        self::assertSame('2026_10_30_000000_create_device_assignment_events_table', Contract::name(1));
        self::assertSame('agribantay_house_safeguards_v1', Contract::name(7));
        $manifest = require dirname(__DIR__, 2).'/scripts/hostinger-mariadb/release-manifest.php';
        self::assertNull($manifest['approval_key_sha256']); // no accidental production activation
        self::assertCount(13, Contract::verifySources(dirname(__DIR__, 2), $manifest['files']));
        $fixtureHashes = require dirname(__DIR__, 2).'/database/compatibility/poultry-house-mariadb/source-hashes.php';
        self::assertSame($manifest['files']['database/compatibility/poultry-house-mariadb/MariaDbPoultryHouseSchema.php'],
            $fixtureHashes['MariaDbPoultryHouseSchema.php']);
        foreach (Contract::units() as $path) {
            self::assertStringNotContainsString('2026_11_01_', $path);
            self::assertStringNotContainsString('ammonia_adc_mv', $path);
        }
    }

    public function test_signature_and_unit_binding_fail_closed(): void
    {
        $config = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'config' => is_file($config) ? $config : null]);
        self::assertNotFalse($key);
        $public = openssl_pkey_get_details($key)['key'];
        $manifest = str_repeat('1', 64);
        $prior = str_repeat('0', 64);
        $approval = $this->approval(1, $manifest, $prior);
        openssl_sign(json_encode($approval, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $signature, $key, OPENSSL_ALGO_SHA256);
        Contract::verifyApproval($approval, base64_encode($signature), $public, 1, $manifest, $prior);
        foreach (['unit' => 2, 'database' => 'wrong', 'endpoint' => '127.0.0.1', 'definer' => 'other@host',
            'source_manifest_sha256' => str_repeat('2', 64), 'backup_sha256' => 'bad'] as $field => $replacement) {
            $bad = $approval;
            $bad[$field] = $replacement;
            try {
                Contract::verifyApproval($bad, base64_encode($signature), $public, 1, $manifest, $prior);
                self::fail('tampered approval accepted: '.$field);
            } catch (RuntimeException $exception) {
                self::assertStringStartsWith('STOP_', $exception->getMessage());
            }
        }
        $this->expectExceptionMessage('STOP_APPROVAL_CONTRACT');
        Contract::verifyApproval($approval, base64_encode($signature), $public, 2, $manifest, $prior);
    }

    public function test_identity_is_bound_to_signed_server_and_port(): void
    {
        $approval = $this->approval(1, str_repeat('1', 64), str_repeat('0', 64));
        $actual = array_intersect_key($approval, array_fill_keys(['database', 'endpoint', 'port', 'server_id', 'current_user', 'version'], true));
        Contract::checkIdentity($actual, $approval);
        $actual['server_id']++;
        $this->expectExceptionMessage('STOP_DATABASE_IDENTITY');
        Contract::checkIdentity($actual, $approval);
    }

    public function test_duplicate_historical_row_is_preserved_and_optional_name_is_rejected(): void
    {
        $duplicate = '2026_08_20_112105_add_safe_readings_count_to_alert_history_table';
        $rows = [['migration' => $duplicate], ['migration' => $duplicate]];
        Contract::expectedHistory($rows, 1);
        $rows[] = ['migration' => Contract::name(1)];
        Contract::expectedHistory($rows, 2);
        $rows[] = ['migration' => '2026_10_10_120000_add_ammonia_adc_mv_to_sensor_readings_table'];
        $this->expectExceptionMessage('STOP_MIGRATION_HISTORY');
        Contract::expectedHistory($rows, 2);
    }
}
