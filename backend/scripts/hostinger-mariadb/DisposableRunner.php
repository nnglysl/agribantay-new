<?php

namespace AgriBantay\HostingerMariaDb;

use PDO;
use RuntimeException;
use Throwable;

/** Never imports data, creates schemas, starts servers, or accepts an endpoint. */
final class DisposableRunner
{
    public function __construct(private string $backend) {}

    /** Accept Unit 3 recovery only after an independent, current schema verification. */
    public static function priorCheckpointForUnit(string $checkpointBytes, array $recoveryFiles, int $unit,
        string $database, string $journalDigest, string $ownershipDigest, string $datadirDigest, string $sourceDigest,
        bool $unitThreeSchemaVerified, int $now): string
    {
        $normalFailure = null;
        try {
            DisposableIdentity::priorCheckpoint($checkpointBytes, $unit, $database, $journalDigest,
                $ownershipDigest, $datadirDigest, $sourceDigest);
        } catch (Throwable $error) {
            $normalFailure = $error;
        }
        if ($normalFailure === null) {
            if ($unit === 4 && $recoveryFiles !== []) throw new RuntimeException('STOP_DISPOSABLE_RECOVERY');
            return hash('sha256', $checkpointBytes);
        }
        if ($unit !== 4) {
            throw $normalFailure;
        }
        if (!$unitThreeSchemaVerified || array_keys($recoveryFiles) !== ['unit-3.recovery.json']) {
            throw new RuntimeException('STOP_DISPOSABLE_RECOVERY', 0, $normalFailure);
        }
        $schemaDigest = hash('sha256', "unit-3-verified-schema-v1\n".$sourceDigest."\n".$journalDigest);
        DisposableIdentity::recoveredPriorCheckpoint($checkpointBytes, $recoveryFiles['unit-3.recovery.json'], $unit,
            $database, $journalDigest, $ownershipDigest, $datadirDigest, $sourceDigest, $schemaDigest, $now);
        return hash('sha256', $checkpointBytes);
    }

    public function run(string $fixturePath, int $unit): void
    {
        if (PHP_SAPI !== 'cli' || $unit < 1 || $unit > 7
            || getenv('POULTRY_HOUSE_MARIADB_PROTOTYPE') !== false || getenv('PHASE8_FIXTURE_TOKEN') !== false) {
            throw new RuntimeException('STOP_DISPOSABLE_CONTEXT');
        }
        $realFixture = realpath($fixturePath);
        $temporary = realpath(sys_get_temp_dir());
        if (!$realFixture || !$temporary || !str_starts_with(strtolower(str_replace('\\', '/', $realFixture)),
            strtolower(str_replace('\\', '/', $temporary)).'/agribantay-phase104-mariadb-')) {
            throw new RuntimeException('STOP_DISPOSABLE_FIXTURE_PATH');
        }
        $fixture = json_decode(file_get_contents($realFixture), true, 512, JSON_THROW_ON_ERROR);
        $scope = DisposableIdentity::configuration($fixture, $realFixture, time());
        $manifest = require __DIR__.'/release-manifest.php';
        if ($manifest['approval_key_sha256'] !== null) {
            throw new RuntimeException('STOP_PRODUCTION_KEY_ACTIVE');
        }
        $paths = Contract::verifySources($this->backend, $manifest['files']);
        $sourceDigest = hash('sha256', json_encode($manifest['files'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        require_once $this->backend.'/vendor/autoload.php';
        // The fixture binds this test-only DSN to a reviewed non-operational loopback port.
        $pdo = new PDO('mysql:host='.DisposableIdentity::HOST.';port='.$scope['port'].';dbname='.$scope['database'].';charset=utf8mb4',
            $scope['username'], $scope['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $actual = $pdo->query('SELECT DATABASE() database_name, VERSION() version, CURRENT_USER() account, @@server_id server_id, @@port port, @@bind_address bind_address, @@datadir datadir, @@foreign_key_checks fk_checks, @@check_constraint_checks check_checks, @@innodb_strict_mode innodb_strict, @@autocommit autocommit_enabled, @@SESSION.sql_mode modes')->fetch();
        DisposableIdentity::server($actual ?: [], $scope);
        $engine = $pdo->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='phase8_fixture_ownership'")->fetchColumn();
        if ($engine !== 'InnoDB') throw new RuntimeException('STOP_DISPOSABLE_OWNERSHIP_ENGINE');
        DisposableIdentity::ownership($pdo->query('SELECT token_sha256,created_at_epoch FROM phase8_fixture_ownership')->fetchAll(),
            $scope['token'], $fixture['created_at'], time());
        DisposableIdentity::grants($pdo->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN), $scope['database']);
        $lockName = 'agribantay-disposable-'.hash('sha256', $scope['database']);
        $lock = $pdo->prepare('SELECT GET_LOCK(?,0)');
        $lock->execute([$lockName]);
        if ((int) $lock->fetchColumn() !== 1) throw new RuntimeException('STOP_DISPOSABLE_LOCK');
        $stream = null;
        try {
            $journal = UnitExecution::journal($pdo);
            Contract::expectedHistory($journal, $unit);
            $journalDigest = hash('sha256', serialize($journal));
            $checkpoint = $scope['checkpoint_dir'].'/unit-'.$unit.'.json';
            if (file_exists($checkpoint) || is_link($checkpoint)) throw new RuntimeException('STOP_CHECKPOINT_EXISTS');
            $priorDigest = str_repeat('0', 64);
            if ($unit > 1) {
                $priorPath = $scope['checkpoint_dir'].'/unit-'.($unit - 1).'.json';
                if (is_link($priorPath) || !is_file($priorPath)) throw new RuntimeException('STOP_DISPOSABLE_CHECKPOINT');
                $bytes = file_get_contents($priorPath);
                $recoveryFiles = [];
                if ($unit === 4) {
                    foreach (scandir($scope['checkpoint_dir']) ?: [] as $entry) {
                        if (str_starts_with($entry, 'unit-3.recovery')) {
                            $path = $scope['checkpoint_dir'].'/'.$entry;
                            if ($entry !== 'unit-3.recovery.json' || is_link($path) || !is_file($path)) {
                                throw new RuntimeException('STOP_DISPOSABLE_RECOVERY');
                            }
                            $recoveryFiles[$entry] = file_get_contents($path);
                        }
                    }
                }
                $unitThreeSchemaVerified = false;
                if ($unit === 4 && $recoveryFiles !== []) {
                    (new UnitExecution)->verifyUnit($pdo, 3, $actual['account']);
                    $unitThreeSchemaVerified = true;
                }
                $priorDigest = self::priorCheckpointForUnit($bytes, $recoveryFiles, $unit, $scope['database'], $journalDigest,
                    hash('sha256', $scope['token']), hash('sha256', $scope['datadir']), $sourceDigest,
                    $unitThreeSchemaVerified, time());
            }
            $execution = new UnitExecution;
            $execution->preflight($pdo, $unit);
            if ($unit > 1) $execution->verifyUnit($pdo, $unit - 1, $actual['account']);
            $baseline = $execution->snapshot($pdo);
            $stream = fopen($checkpoint, 'x');
            if (!$stream) throw new RuntimeException('STOP_CHECKPOINT_CREATE');
            UnitExecution::checkpoint($stream, ['state' => 'starting', 'target' => 'disposable', 'unit' => $unit,
                'database' => $scope['database'], 'datadir_sha256' => hash('sha256', $scope['datadir']),
                'ownership_sha256' => hash('sha256', $scope['token']), 'source_manifest_sha256' => $sourceDigest,
                'prior_checkpoint_sha256' => $priorDigest, 'journal_sha256' => $journalDigest,
                'baseline_sha256' => hash('sha256', serialize($baseline))]);
            Contract::verifySources($this->backend, $manifest['files']);
            $config = ['driver' => 'mysql', 'host' => DisposableIdentity::HOST, 'port' => $scope['port'],
                'database' => $scope['database'], 'username' => $scope['username'], 'password' => $scope['password'],
                'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true];
            $execution->execute($pdo, $unit, $paths, $journal, $baseline, $actual['account'], $config,
                $unit >= 3 && $unit <= 6 ? static function () use ($scope): void {
                    putenv('POULTRY_HOUSE_MARIADB_PROTOTYPE=1');
                    putenv('PHASE8_FIXTURE_TOKEN='.$scope['token']);
                } : null,
                static function (): void {
                    putenv('POULTRY_HOUSE_MARIADB_PROTOTYPE');
                    putenv('PHASE8_FIXTURE_TOKEN');
                });
            UnitExecution::checkpoint($stream, ['state' => 'verified', 'target' => 'disposable', 'unit' => $unit,
                'database' => $scope['database'], 'journal_sha256' => hash('sha256', serialize(UnitExecution::journal($pdo))),
                'baseline_sha256' => hash('sha256', serialize($baseline))]);
        } catch (Throwable $error) {
            if (is_resource($stream)) {
                UnitExecution::checkpoint($stream, ['state' => 'stopped_unknown_partial_ddl', 'unit' => $unit, 'database' => $scope['database']]);
            }
            throw $error;
        } finally {
            putenv('POULTRY_HOUSE_MARIADB_PROTOTYPE');
            putenv('PHASE8_FIXTURE_TOKEN');
            if (is_resource($stream)) fclose($stream);
            $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lockName]);
        }
    }
}
