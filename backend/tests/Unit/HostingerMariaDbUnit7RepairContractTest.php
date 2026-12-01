<?php

namespace Tests\Unit;

use AgriBantay\HostingerMariaDbUnit7Repair\RepairContract;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__, 2).'/scripts/hostinger-mariadb-unit7-repair/RepairContract.php';

/** Pure unit tests only: no PDO, Laravel bootstrap, SQL, or production state. */
final class HostingerMariaDbUnit7RepairContractTest extends TestCase
{
    private function approval(string $source): array
    {
        return ['database' => RepairContract::DATABASE, 'endpoint' => '203.0.113.10', 'port' => 3306, 'server_id' => 99,
            'creator' => 'creator@host', 'trigger_definer' => 'creator@host', 'version' => RepairContract::VERSION,
            'source_manifest_sha256' => $source, 'expected_journal_sha256' => str_repeat('a', 64),
            'expected_schema_sha256' => str_repeat('b', 64), 'expected_records_sha256' => str_repeat('c', 64),
            'backup_sha256' => str_repeat('d', 64), 'maintenance_evidence_sha256' => str_repeat('e', 64),
            'not_before' => time() - 5, 'expires_at' => time() + 60, 'nonce' => str_repeat('f', 32)];
    }

    public function test_contract_is_unit7_only_and_release_is_inert(): void
    {
        self::assertCount(6, RepairContract::migrations());
        self::assertSame('agribantay_house_safeguards_v1', RepairContract::PROCEDURE);
        $manifest = require dirname(__DIR__, 2).'/scripts/hostinger-mariadb-unit7-repair/release-manifest.php';
        self::assertNull($manifest['approval_key_sha256']);
        self::assertCount(5, RepairContract::sources(dirname(__DIR__, 2), $manifest['files']));
    }

    public function test_approval_binds_creator_definer_target_and_pre_repair_digests(): void
    {
        $config = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'config' => is_file($config) ? $config : null]);
        self::assertNotFalse($key); $public = openssl_pkey_get_details($key)['key']; $source = str_repeat('1', 64); $approval = $this->approval($source);
        openssl_sign(RepairContract::canonicalApproval($approval), $raw, $key, OPENSSL_ALGO_SHA256);
        RepairContract::approval(json_encode($approval, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), base64_encode($raw), $public, $source);
        foreach (['trigger_definer' => 'other@host', 'expected_records_sha256' => 'bad', 'server_id' => 0] as $keyName => $value) {
            $bad = $approval; $bad[$keyName] = $value;
            try { RepairContract::approval(json_encode($bad, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), base64_encode($raw), $public, $source); self::fail('unsafe approval accepted'); }
            catch (RuntimeException $e) { self::assertStringStartsWith('STOP_REPAIR_', $e->getMessage()); }
        }
    }

    public function test_identity_rejects_a_wrong_server_or_creator(): void
    {
        $approval = $this->approval(str_repeat('1', 64));
        $actual = ['database' => RepairContract::DATABASE, 'endpoint' => '203.0.113.10', 'port' => 3306, 'server_id' => 99, 'creator' => 'creator@host', 'version' => RepairContract::VERSION];
        RepairContract::identity($actual, $approval); $actual['creator'] = 'other@host';
        $this->expectExceptionMessage('STOP_REPAIR_IDENTITY'); RepairContract::identity($actual, $approval);
    }

    public function test_request_accepts_an_outside_writable_checkpoint_directory(): void
    {
        $root = sys_get_temp_dir().'/agribantay-unit7-request-'.bin2hex(random_bytes(8));
        $checkpoint = $root.'/checkpoints';
        mkdir($checkpoint, 0700, true);
        $files = [];
        try {
            foreach (['tls-ca', 'approval', 'signature', 'public-key', 'backup', 'maintenance'] as $name) {
                $files[$name] = $root.'/'.$name;
                file_put_contents($files[$name], $name);
            }
            $request = ['endpoint' => '203.0.113.10', 'port' => 3306, 'database' => RepairContract::DATABASE,
                'username' => 'repair', 'password' => 'secret', 'tls_ca' => $files['tls-ca'],
                'approval_file' => $files['approval'], 'signature_file' => $files['signature'],
                'public_key_file' => $files['public-key'], 'backup_evidence_file' => $files['backup'],
                'maintenance_evidence_file' => $files['maintenance'], 'checkpoint_dir' => $checkpoint];

            self::assertSame($checkpoint, RepairContract::request(json_encode($request, JSON_THROW_ON_ERROR), dirname(__DIR__, 2))['checkpoint_dir']);
        } finally {
            foreach ($files as $file) @unlink($file);
            @rmdir($checkpoint); @rmdir($root);
        }
    }
}
