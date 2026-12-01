<?php

namespace Tests\Unit;

use AgriBantay\HostingerMariaDb\Contract;
use AgriBantay\HostingerMariaDb\DisposableIdentity;
use AgriBantay\HostingerMariaDb\DisposableRunner;
use AgriBantay\HostingerMariaDb\UnitExecution;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__, 2).'/scripts/hostinger-mariadb/Contract.php';
require_once dirname(__DIR__, 2).'/scripts/hostinger-mariadb/DisposableIdentity.php';
require_once dirname(__DIR__, 2).'/scripts/hostinger-mariadb/UnitExecution.php';
require_once dirname(__DIR__, 2).'/scripts/hostinger-mariadb/DisposableRunner.php';

/** Pure identity and ledger tests. No PDO instance or migration is created. */
final class HostingerMariaDbDisposableContractTest extends TestCase
{
    private array $paths = [];

    private function fixture(): array
    {
        $database = 'agribantay_house_phase8_'.bin2hex(random_bytes(6));
        $root = sys_get_temp_dir().'/agribantay-phase104-mariadb-'.bin2hex(random_bytes(6));
        $environment = $root.'/environments/'.$database;
        $checkpoints = $environment.'/checkpoints';
        foreach ([$root, $root.'/data', $root.'/environments', $environment, $checkpoints] as $path) {
            mkdir($path, 0700);
            $this->paths[] = $path;
        }
        $manifest = $environment.'/fixture.json';
        file_put_contents($manifest, '{}');
        $this->paths[] = $manifest;
        return [[
            'database' => $database, 'token' => bin2hex(random_bytes(32)),
            'username' => 'p3m_'.bin2hex(random_bytes(6)), 'password' => bin2hex(random_bytes(24)),
            'datadir' => $root.'/data', 'checkpoint_dir' => $checkpoints, 'port' => 3317, 'created_at' => time(),
        ], $manifest];
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->paths) as $path) {
            if (is_file($path)) unlink($path); else rmdir($path);
        }
        $this->paths = [];
    }

    public function test_private_fixture_accepts_only_exact_local_configuration(): void
    {
        [$fixture, $manifest] = $this->fixture();
        $scope = DisposableIdentity::configuration($fixture, $manifest, time());
        self::assertSame($fixture['database'], $scope['database']);
        foreach ([['database' => Contract::DATABASE], ['username' => 'root'], ['token' => 'bad'],
            ['created_at' => time() - 90000], ['host' => 'hostinger.example'], ['port' => 3306], ['port' => 3400]] as $change) {
            $bad = array_replace($fixture, $change);
            try {
                DisposableIdentity::configuration($bad, $manifest, time());
                self::fail('unsafe fixture accepted');
            } catch (RuntimeException $e) {
                self::assertStringStartsWith('STOP_DISPOSABLE_', $e->getMessage());
            }
        }
    }

    public function test_server_identity_rejects_wrong_version_port_datadir_schema_and_account(): void
    {
        [$fixture, $manifest] = $this->fixture();
        $scope = DisposableIdentity::configuration($fixture, $manifest, time());
        $server = ['database_name' => $scope['database'], 'version' => '11.8.9-MariaDB', 'port' => $scope['port'],
            'bind_address' => '127.0.0.1', 'datadir' => $scope['datadir'], 'account' => $scope['username'].'@127.0.0.1',
            'server_id' => 41, 'fk_checks' => 1, 'check_checks' => 1, 'innodb_strict' => 1,
            'autocommit_enabled' => 1, 'modes' => 'STRICT_TRANS_TABLES'];
        DisposableIdentity::server($server, $scope);
        foreach (['database_name' => Contract::DATABASE, 'version' => '8.0.46', 'port' => 3306,
            'bind_address' => '0.0.0.0', 'datadir' => sys_get_temp_dir(), 'account' => 'root@localhost',
            'fk_checks' => 0, 'check_checks' => 0, 'modes' => 'ORACLE'] as $field => $value) {
            $bad = $server;
            $bad[$field] = $value;
            try {
                DisposableIdentity::server($bad, $scope);
                self::fail('wrong server accepted: '.$field);
            } catch (RuntimeException $e) {
                self::assertSame('STOP_DISPOSABLE_SERVER', $e->getMessage());
            }
        }
    }

    public function test_ownership_grants_and_checkpoint_chain_are_exact(): void
    {
        [$fixture] = $this->fixture();
        DisposableIdentity::ownership([['token_sha256' => hash('sha256', $fixture['token']),
            'created_at_epoch' => $fixture['created_at']]], $fixture['token'], $fixture['created_at'], time());
        $grants = ['GRANT USAGE ON *.* TO `'.$fixture['username'].'`@`127.0.0.1`',
            'GRANT ALL PRIVILEGES ON `'.$fixture['database'].'`.* TO `'.$fixture['username'].'`@`127.0.0.1`'];
        DisposableIdentity::grants($grants, $fixture['database']);
        try {
            DisposableIdentity::grants([$grants[0], 'GRANT ALL PRIVILEGES ON `'.Contract::DATABASE.'`.* TO `root`@`localhost`'], $fixture['database']);
            self::fail('production grant accepted');
        } catch (RuntimeException $e) {
            self::assertSame('STOP_DISPOSABLE_GRANTS', $e->getMessage());
        }
        $journal = str_repeat('a', 64);
        $ownership = hash('sha256', $fixture['token']);
        $datadir = str_repeat('b', 64);
        $source = str_repeat('c', 64);
        $bytes = json_encode(['state' => 'starting', 'target' => 'disposable', 'unit' => 1, 'database' => $fixture['database'],
            'ownership_sha256' => $ownership, 'datadir_sha256' => $datadir, 'source_manifest_sha256' => $source])."\n"
            .json_encode(['state' => 'verified', 'target' => 'disposable', 'unit' => 1, 'database' => $fixture['database'], 'journal_sha256' => $journal])."\n";
        DisposableIdentity::priorCheckpoint($bytes, 2, $fixture['database'], $journal, $ownership, $datadir, $source);
        foreach ([[$bytes, 3], [str_replace('verified', 'stopped', $bytes), 2]] as [$bad, $unit]) {
            try {
                DisposableIdentity::priorCheckpoint($bad, $unit, $fixture['database'], $journal, $ownership, $datadir, $source);
                self::fail('bad checkpoint accepted');
            } catch (RuntimeException $e) {
                self::assertSame('STOP_DISPOSABLE_CHECKPOINT', $e->getMessage());
            }
        }
        $this->expectExceptionMessage('STOP_DISPOSABLE_OWNERSHIP');
        DisposableIdentity::ownership([], $fixture['token'], $fixture['created_at'], time());
    }

    public function test_six_exact_migrations_and_real_duplicate_history(): void
    {
        self::assertCount(6, Contract::units());
        self::assertSame('agribantay_house_safeguards_v1', Contract::name(7));
        $duplicate = '2026_08_20_112105_add_safe_readings_count_to_alert_history_table';
        $rows = [['id' => 38, 'migration' => $duplicate, 'batch' => 16],
            ['id' => 39, 'migration' => $duplicate, 'batch' => 17]];
        for ($unit = 1; $unit <= 7; $unit++) {
            Contract::expectedHistory($rows, $unit);
            if ($unit <= 6) $rows[] = ['id' => 73 + $unit, 'migration' => Contract::name($unit), 'batch' => 47 + $unit];
        }
        self::assertSame($duplicate, $rows[0]['migration']);
        self::assertSame($duplicate, $rows[1]['migration']);
    }

    public function test_snapshot_and_checkpoint_limits_fail_closed(): void
    {
        UnitExecution::assertBudget(100000, 268435456, 2097152);
        UnitExecution::assertCheckpointWrite(10, 10, true);
        foreach ([[100001, 0, 0], [0, 268435457, 0], [0, 0, 2097153]] as [$rows, $bytes, $row]) {
            try {
                UnitExecution::assertBudget($rows, $bytes, $row);
                self::fail('unbounded snapshot accepted');
            } catch (RuntimeException $e) {
                self::assertSame('STOP_SNAPSHOT_BUDGET', $e->getMessage());
            }
        }
        $this->expectExceptionMessage('STOP_CHECKPOINT_INCOMPLETE');
        UnitExecution::assertCheckpointWrite(9, 10, true);
    }

    public function test_failed_checkpoint_recovery_sidecar_is_hash_bound_and_fail_closed(): void
    {
        [$fixture] = $this->fixture();
        $ownership = hash('sha256', $fixture['token']); $datadir = str_repeat('b', 64);
        $source = str_repeat('c', 64); $journal = str_repeat('d', 64); $schema = str_repeat('e', 64);
        $failed = json_encode(['state' => 'starting', 'target' => 'disposable', 'unit' => 3, 'database' => $fixture['database'],
            'ownership_sha256' => $ownership, 'datadir_sha256' => $datadir, 'source_manifest_sha256' => $source])."\n"
            .json_encode(['state' => 'stopped_unknown_partial_ddl', 'unit' => 3, 'database' => $fixture['database']])."\n";
        $sidecar = json_encode(['state' => 'verified_recovery', 'failed_checkpoint_sha256' => hash('sha256', $failed),
            'unit' => 3, 'database' => $fixture['database'], 'ownership_sha256' => $ownership, 'datadir_sha256' => $datadir,
            'source_manifest_sha256' => $source, 'journal_sha256' => $journal, 'schema_sha256' => $schema, 'verified_at' => time()]);
        DisposableIdentity::recoveredPriorCheckpoint($failed, $sidecar, 4, $fixture['database'], $journal, $ownership, $datadir, $source, $schema, time());
        foreach ([str_replace('verified_recovery', 'verified', $sidecar), str_replace($schema, str_repeat('f', 64), $sidecar), $sidecar.'x',
            str_replace('stopped_unknown_partial_ddl', 'verified', $failed)] as $bad) {
            $checkpoint = str_contains($bad, '"state":"starting"') ? $bad : $failed;
            try { DisposableIdentity::recoveredPriorCheckpoint($checkpoint, $bad, 4, $fixture['database'], $journal, $ownership, $datadir, $source, $schema, time()); self::fail('bad recovery accepted'); }
            catch (RuntimeException $e) { self::assertSame('STOP_DISPOSABLE_RECOVERY', $e->getMessage()); }
        }
    }

    public function test_runner_accepts_only_current_verified_or_hash_bound_unit_three_recovery(): void
    {
        [$fixture] = $this->fixture();
        $ownership = hash('sha256', $fixture['token']); $datadir = str_repeat('b', 64);
        $source = str_repeat('c', 64); $journal = str_repeat('d', 64);
        $normal = json_encode(['state' => 'starting', 'target' => 'disposable', 'unit' => 3, 'database' => $fixture['database'],
            'ownership_sha256' => $ownership, 'datadir_sha256' => $datadir, 'source_manifest_sha256' => $source])."\n"
            .json_encode(['state' => 'verified', 'target' => 'disposable', 'unit' => 3, 'database' => $fixture['database'], 'journal_sha256' => $journal])."\n";
        self::assertSame(hash('sha256', $normal), DisposableRunner::priorCheckpointForUnit($normal, [], 4, $fixture['database'], $journal,
            $ownership, $datadir, $source, false, time()));
        self::assertSame(hash('sha256', $normal), DisposableRunner::priorCheckpointForUnit($normal, [], 4, $fixture['database'], $journal,
            $ownership, $datadir, $source, true, time()));
        $failed = json_encode(['state' => 'starting', 'target' => 'disposable', 'unit' => 3, 'database' => $fixture['database'],
            'ownership_sha256' => $ownership, 'datadir_sha256' => $datadir, 'source_manifest_sha256' => $source])."\n"
            .json_encode(['state' => 'stopped_unknown_partial_ddl', 'unit' => 3, 'database' => $fixture['database']])."\n";
        $schema = hash('sha256', "unit-3-verified-schema-v1\n".$source."\n".$journal);
        $sidecar = json_encode(['state' => 'verified_recovery', 'failed_checkpoint_sha256' => hash('sha256', $failed), 'unit' => 3,
            'database' => $fixture['database'], 'ownership_sha256' => $ownership, 'datadir_sha256' => $datadir,
            'source_manifest_sha256' => $source, 'journal_sha256' => $journal, 'schema_sha256' => $schema, 'verified_at' => time()]);
        self::assertSame(hash('sha256', $failed), DisposableRunner::priorCheckpointForUnit($failed,
            ['unit-3.recovery.json' => $sidecar], 4, $fixture['database'], $journal, $ownership, $datadir, $source, true, time()));
        foreach ([[[], false], [['unit-3.recovery.json' => $sidecar], false],
            [['unit-3.recovery.json' => $sidecar, 'unit-3.recovery-copy.json' => $sidecar], true]] as [$files, $verified]) {
            try { DisposableRunner::priorCheckpointForUnit($failed, $files, 4, $fixture['database'], $journal, $ownership, $datadir, $source, $verified, time()); self::fail('unsafe recovery accepted'); }
            catch (RuntimeException $e) { self::assertSame('STOP_DISPOSABLE_RECOVERY', $e->getMessage()); }
        }
    }
}
