<?php

namespace AgriBantay\HostingerMariaDb;

use App\Services\PoultryHouseFoundationReadiness as Readiness;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Migrations\DatabaseMigrationRepository;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Facade;
use PDO;
use RuntimeException;

/** Common, exact-path one-unit work. Callers must establish target authority first. */
final class UnitExecution
{
    private const MAX_ROWS = 100000;
    private const MAX_BYTES = 268435456;
    private const MAX_ROW_BYTES = 2097152;

    public static function journal(PDO $pdo): array
    {
        return $pdo->query('SELECT id,migration,batch FROM migrations ORDER BY id')->fetchAll();
    }

    public static function checkpoint($stream, array $record): void
    {
        $bytes = json_encode($record, JSON_THROW_ON_ERROR)."\n";
        $written = fwrite($stream, $bytes);
        self::assertCheckpointWrite($written, strlen($bytes), fflush($stream));
    }

    public static function assertCheckpointWrite(int|false $written, int $expected, bool $flushed): void
    {
        if ($written !== $expected || !$flushed) {
            throw new RuntimeException('STOP_CHECKPOINT_INCOMPLETE');
        }
    }

    public static function assertBudget(int $rows, int $bytes, int $rowBytes): void
    {
        if ($rows > self::MAX_ROWS || $bytes > self::MAX_BYTES || $rowBytes > self::MAX_ROW_BYTES) {
            throw new RuntimeException('STOP_SNAPSHOT_BUDGET');
        }
    }

    public function snapshot(PDO $pdo): array
    {
        $out = [];
        $rows = 0;
        $bytes = 0;
        foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
            if (!preg_match('/\A[a-z_][a-z0-9_]*\z/D', $table)) throw new RuntimeException('STOP_TABLE_IDENTIFIER');
            if ($table === 'migrations') continue;
            $columns = $pdo->query('SHOW COLUMNS FROM `'.$table.'`')->fetchAll(PDO::FETCH_COLUMN);
            if (!$columns || array_filter($columns, static fn ($column) => !preg_match('/\A[a-z_][a-z0-9_]*\z/D', $column))) {
                throw new RuntimeException('STOP_COLUMN_IDENTIFIER');
            }
            $out[$table] = ['columns' => $columns, 'hash' => $this->tableDigest($pdo, $table, $columns, $rows, $bytes)];
        }
        return $out;
    }

    public function preserved(PDO $pdo, array $baseline): void
    {
        $rows = 0;
        $bytes = 0;
        foreach ($baseline as $table => $old) {
            if ($old['hash'] !== $this->tableDigest($pdo, $table, $old['columns'], $rows, $bytes)) {
                throw new RuntimeException('STOP_EXISTING_RECORD_CHANGED');
            }
        }
    }

    private function tableDigest(PDO $pdo, string $table, array $columns, int &$rows, int &$bytes): string
    {
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        $statement = null;
        try {
            $statement = $pdo->query('SELECT `'.implode('`,`', $columns).'` FROM `'.$table.'`');
            $hashes = [];
            while (($row = $statement->fetch(PDO::FETCH_NUM)) !== false) {
                $serialized = serialize($row);
                $rows++;
                $bytes += strlen($serialized);
                self::assertBudget($rows, $bytes, strlen($serialized));
                $hashes[] = hash('sha256', $serialized);
            }
            sort($hashes, SORT_STRING);
            return hash('sha256', serialize($hashes));
        } finally {
            if ($statement) $statement->closeCursor();
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        }
    }

    public function preflight(PDO $pdo, int $unit): void
    {
        $tables = $pdo->query('SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach (['users', 'farms', 'sensors', 'sensor_readings', 'alert_history', 'migrations'] as $table) {
            if (($tables[$table] ?? '') !== 'InnoDB') throw new RuntimeException('STOP_BASELINE_ENGINE');
        }
        foreach (['users', 'farms', 'sensors', 'sensor_readings', 'alert_history'] as $table) {
            $q = $pdo->prepare('SELECT COLUMN_TYPE,IS_NULLABLE,COLUMN_KEY,EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=\'id\'');
            $q->execute([$table]);
            $id = $q->fetch();
            if (!$id || !preg_match('/\Abigint(?:\(20\))? unsigned\z/D', $id['COLUMN_TYPE']) || $id['IS_NULLABLE'] !== 'NO'
                || $id['COLUMN_KEY'] !== 'PRI' || !str_contains($id['EXTRA'], 'auto_increment')) throw new RuntimeException('STOP_BASELINE_ID');
        }
        if ($unit >= 3 && (($tables['device_assignment_events'] ?? '') !== 'InnoDB' || ($tables['farm_control_documents'] ?? '') !== 'InnoDB')) {
            throw new RuntimeException('STOP_PREREQUISITE_TABLE');
        }
        $planned = ['device_assignment_events', 'farm_control_documents', 'poultry_houses', 'poultry_house_initializations'];
        foreach ($planned as $i => $table) {
            $first = [1, 2, 3, 3][$i];
            if (($unit <= $first && isset($tables[$table])) || ($unit > $first && !isset($tables[$table]))) throw new RuntimeException('STOP_PARTIAL_TABLE');
        }
        $manifest = Readiness::manifest();
        $stage = $unit - 3;
        foreach (['indexes' => ['STATISTICS', 'INDEX_NAME', 'TABLE_SCHEMA'], 'foreign_keys' => ['TABLE_CONSTRAINTS', 'CONSTRAINT_NAME', 'TABLE_SCHEMA'],
            'checks' => ['CHECK_CONSTRAINTS', 'CONSTRAINT_NAME', 'CONSTRAINT_SCHEMA'], 'triggers' => ['TRIGGERS', 'TRIGGER_NAME', 'TRIGGER_SCHEMA']]
            as $kind => [$catalog, $column, $scope]) {
            $present = $pdo->query('SELECT '.$column.' FROM information_schema.'.$catalog.' WHERE '.$scope.'=DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
            foreach ($manifest[$kind] as $name => $definition) {
                $first = $kind === 'indexes' ? $definition[3] : ($kind === 'foreign_keys' ? $definition[4] : ($kind === 'checks' ? $definition[1] : $definition[2]));
                if (in_array($name, $present, true) !== ($first <= $stage)) throw new RuntimeException('STOP_PARTIAL_OBJECT');
            }
        }
        foreach ($manifest['columns'] as $table => $columns) {
            $q = $pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
            $q->execute([$table]);
            $present = $q->fetchAll(PDO::FETCH_COLUMN);
            foreach ($columns as $column) {
                $first = $table === 'farms' ? 3 : ($table === 'device_assignment_events' ? 4 : ($table === 'sensors' ? 5 : 6));
                if (in_array($column, $present, true) !== ($unit > $first)) throw new RuntimeException('STOP_PARTIAL_COLUMN');
            }
        }
        if ($pdo->query("SELECT ROUTINE_NAME FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE() AND ROUTINE_NAME='agribantay_house_safeguards_v1'")->fetchColumn()) {
            throw new RuntimeException('STOP_EXISTING_PROCEDURE');
        }
    }

    /** Runs exactly one hash-verified path. Authority callbacks are caller-specific. */
    public function execute(PDO $pdo, int $unit, array $paths, array $journal, array $baseline, string $definer,
        array $connectionConfig, ?callable $before = null, ?callable $after = null): void
    {
        if ($unit < 1 || $unit > 7 || array_keys($paths) !== array_keys((require __DIR__.'/release-manifest.php')['files'])) {
            throw new RuntimeException('STOP_EXECUTION_SCOPE');
        }
        $oldApp = Facade::getFacadeApplication();
        $capsule = new Manager;
        $capsule->addConnection($connectionConfig);
        $connection = $capsule->getConnection();
        $connection->setPdo($pdo);
        $container = $capsule->getContainer();
        $container->instance('db', $capsule->getDatabaseManager());
        $container->bind('db.schema', fn () => $connection->getSchemaBuilder());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
        try {
            $before?->__invoke();
            if ($unit <= 6) {
                $path = $paths[Contract::units()[$unit - 1]];
                $repository = new DatabaseMigrationRepository($capsule->getDatabaseManager(), 'migrations');
                $migrator = new Migrator($repository, $capsule->getDatabaseManager(), new Filesystem);
                $ran = $migrator->run([$path], ['step' => true]);
                if (array_values($ran) !== [$path]) throw new RuntimeException('STOP_EXECUTED_PATH');
                $afterJournal = self::journal($pdo);
                $addition = array_slice($afterJournal, count($journal));
                if (array_slice($afterJournal, 0, count($journal)) !== $journal || count($addition) !== 1
                    || $addition[0]['migration'] !== Contract::name($unit)
                    || (int) $addition[0]['batch'] !== max(array_column($journal, 'batch')) + 1) {
                    throw new RuntimeException('STOP_JOURNAL_APPEND');
                }
            } else {
                $pdo->exec(Readiness::auditProcedureSql('mariadb'));
                if (self::journal($pdo) !== $journal) throw new RuntimeException('STOP_PROCEDURE_LEDGER');
            }
            $this->preserved($pdo, $baseline);
            $this->verifyUnit($pdo, $unit, $definer);
        } finally {
            try {
                $after?->__invoke();
            } finally {
                Facade::clearResolvedInstances();
                Facade::setFacadeApplication($oldApp);
            }
        }
    }

    public function verifyUnit(PDO $pdo, int $unit, string $definer): void
    {
        if ($unit === 1 || $unit === 2) {
            $table = $unit === 1 ? 'device_assignment_events' : 'farm_control_documents';
            $q = $pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
            $q->execute([$table]);
            if ($q->fetchColumn() !== 'InnoDB') throw new RuntimeException('STOP_PREREQUISITE_ENGINE');
            $q = $pdo->prepare('SELECT COLUMN_TYPE,IS_NULLABLE,COLUMN_KEY,EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=\'id\'');
            $q->execute([$table]);
            $id = $q->fetch();
            if (!$id || !preg_match('/\Abigint(?:\(20\))? unsigned\z/D', $id['COLUMN_TYPE'])
                || $id['IS_NULLABLE'] !== 'NO' || $id['COLUMN_KEY'] !== 'PRI' || !str_contains($id['EXTRA'], 'auto_increment')) {
                throw new RuntimeException('STOP_PREREQUISITE_ID');
            }
            $required = $unit === 1 ? ['id', 'sensor_id', 'activity_log_id', 'from_farm_id', 'to_farm_id', 'reading_floor_id', 'alert_floor_id', 'occurred_at']
                : ['id', 'farm_id', 'uploaded_by', 'uploader_name', 'category', 'original_name', 'file_path', 'mime_type', 'file_size'];
            $q = $pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
            $q->execute([$table]);
            if (array_diff($required, $q->fetchAll(PDO::FETCH_COLUMN))) throw new RuntimeException('STOP_PREREQUISITE_DEFINITION');
            $indexes = $unit === 1
                ? ['device_assignment_events_activity_log_id_unique' => ['activity_log_id', true],
                    'device_assignment_events_sensor_id_activity_log_id_index' => ['sensor_id,activity_log_id', false]]
                : ['farm_control_documents_file_path_unique' => ['file_path', true],
                    'farm_control_documents_farm_id_category_id_index' => ['farm_id,category,id', false]];
            foreach ($indexes as $name => [$columns, $unique]) {
                $q = $pdo->prepare('SELECT COLUMN_NAME,NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=? ORDER BY SEQ_IN_INDEX');
                $q->execute([$table, $name]);
                $rows = $q->fetchAll();
                if (implode(',', array_column($rows, 'COLUMN_NAME')) !== $columns
                    || array_unique(array_column($rows, 'NON_UNIQUE')) !== [$unique ? 0 : 1]) {
                    throw new RuntimeException('STOP_PREREQUISITE_INDEX');
                }
            }
            if ($unit === 2) {
                foreach (['farm_control_documents_farm_id_foreign' => ['farms', 'RESTRICT'],
                    'farm_control_documents_uploaded_by_foreign' => ['users', 'SET NULL']] as $name => [$parent, $delete]) {
                    $q = $pdo->prepare('SELECT k.REFERENCED_TABLE_NAME,r.DELETE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME WHERE k.CONSTRAINT_SCHEMA=DATABASE() AND k.CONSTRAINT_NAME=?');
                    $q->execute([$name]);
                    $row = $q->fetch();
                    if (!$row || $row['REFERENCED_TABLE_NAME'] !== $parent || $row['DELETE_RULE'] !== $delete) {
                        throw new RuntimeException('STOP_PREREQUISITE_FOREIGN_KEY');
                    }
                }
            }
            return;
        }
        if ($unit === 7) {
            $routine = $pdo->query("SELECT ROUTINE_DEFINITION,SECURITY_TYPE,SQL_DATA_ACCESS,DEFINER FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE() AND ROUTINE_NAME='agribantay_house_safeguards_v1'")->fetch();
            $sql = Readiness::auditProcedureSql('mariadb');
            if (!$routine || $routine['SECURITY_TYPE'] !== 'DEFINER' || $routine['SQL_DATA_ACCESS'] !== 'READS SQL DATA'
                || $routine['DEFINER'] !== $definer
                || Readiness::canonical($routine['ROUTINE_DEFINITION']) !== Readiness::canonical(substr($sql, strpos($sql, 'BEGIN')))) {
                throw new RuntimeException('STOP_PROCEDURE_VERIFICATION');
            }
            $call = $pdo->query('CALL '.Readiness::AUDIT_PROCEDURE.'()');
            $result = $call->fetch();
            while ($call->nextRowset()) {}
            $call->closeCursor();
            if (!$result || (int) $result['safeguards_ok'] !== 1 || $result['contract_id'] !== Readiness::contractId('mariadb')) {
                throw new RuntimeException('STOP_PROCEDURE_AUDIT');
            }
            return;
        }
        $manifest = Readiness::manifest();
        $stage = $unit - 2;
        if ((int) $pdo->query('SELECT COUNT(*) FROM poultry_houses')->fetchColumn() !== 0
            || (int) $pdo->query('SELECT COUNT(*) FROM poultry_house_initializations')->fetchColumn() !== 0
            || (int) $pdo->query('SELECT COUNT(*) FROM farms WHERE last_house_number<>0 OR house_inventory_verified_at IS NOT NULL')->fetchColumn() !== 0) {
            throw new RuntimeException('STOP_LEGACY_INVENTORY_CLAIM');
        }
        if ($stage >= 3) {
            $slot = $pdo->query("SELECT EXTRA,GENERATION_EXPRESSION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='sensors' AND COLUMN_NAME='active_house_slot'")->fetch();
            if (!$slot || $slot['EXTRA'] !== 'STORED GENERATED'
                || Readiness::canonical($slot['GENERATION_EXPRESSION']) !== Readiness::canonical("case when status='Active' then poultry_house_id else NULL end")) {
                throw new RuntimeException('STOP_GENERATED_SLOT');
            }
        }
        if ($stage >= 4) {
            $jsonCheck = $pdo->query("SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME='measurement_context'")->fetchColumn();
            if ($jsonCheck === false || Readiness::canonical($jsonCheck) !== Readiness::canonical('json_valid(measurement_context)')) {
                throw new RuntimeException('STOP_JSON_CHECK');
            }
        }
        foreach ($manifest['indexes'] as $name => [$table, $columns, $unique, $first]) {
            if ($first > $stage) continue;
            $q = $pdo->prepare('SELECT COLUMN_NAME,NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=? ORDER BY SEQ_IN_INDEX');
            $q->execute([$table, $name]);
            $rows = $q->fetchAll();
            if (implode(',', array_column($rows, 'COLUMN_NAME')) !== $columns || array_unique(array_column($rows, 'NON_UNIQUE')) !== [$unique ? 0 : 1]) {
                throw new RuntimeException('STOP_INDEX_VERIFICATION');
            }
        }
        foreach ($manifest['foreign_keys'] as $name => [$table, $columns, $parent, $references, $first]) {
            if ($first > $stage) continue;
            $q = $pdo->prepare('SELECT TABLE_NAME,COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME=? ORDER BY ORDINAL_POSITION');
            $q->execute([$name]);
            $rows = $q->fetchAll();
            if (!$rows || array_unique(array_column($rows, 'TABLE_NAME')) !== [$table]
                || implode(',', array_column($rows, 'COLUMN_NAME')) !== $columns
                || array_unique(array_column($rows, 'REFERENCED_TABLE_NAME')) !== [$parent]
                || implode(',', array_column($rows, 'REFERENCED_COLUMN_NAME')) !== $references) {
                throw new RuntimeException('STOP_FOREIGN_KEY_VERIFICATION');
            }
            $rules = $pdo->prepare('SELECT DELETE_RULE,UPDATE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME=?');
            $rules->execute([$name]);
            $rule = $rules->fetch();
            if (!$rule || $rule['DELETE_RULE'] !== 'RESTRICT' || $rule['UPDATE_RULE'] !== 'RESTRICT') {
                throw new RuntimeException('STOP_FOREIGN_KEY_RULE');
            }
        }
        foreach ($manifest['checks'] as $name => [$expression, $first]) {
            if ($first > $stage) continue;
            $q = $pdo->prepare('SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME=?');
            $q->execute([$name]);
            $actual = $q->fetchColumn();
            if ($actual === false || self::canonicalCheckExpression($actual) !== self::canonicalCheckExpression($expression)) {
                throw new RuntimeException('STOP_CHECK_VERIFICATION');
            }
        }
        $triggers = Readiness::triggerContract('mariadb');
        foreach ($manifest['triggers'] as $name => [$table, $event, $first]) {
            if ($first > $stage) continue;
            $q = $pdo->prepare('SELECT EVENT_OBJECT_TABLE,EVENT_MANIPULATION,ACTION_TIMING,ACTION_STATEMENT,DEFINER FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME=?');
            $q->execute([$name]);
            $row = $q->fetch();
            if (!$row || $row['EVENT_OBJECT_TABLE'] !== $table || $row['EVENT_MANIPULATION'] !== $event
                || $row['ACTION_TIMING'] !== 'BEFORE' || $row['DEFINER'] !== $definer
                || hash('sha256', Readiness::canonical($row['ACTION_STATEMENT'])) !== $triggers[$name][2]) {
                throw new RuntimeException('STOP_TRIGGER_VERIFICATION');
            }
        }
    }

    /**
     * MariaDB may discard grouping parentheses around a whole CHECK expression
     * and around simple comparisons. Keep parentheses that group boolean or
     * arithmetic expressions, so operator precedence remains part of the
     * comparison contract.
     */
    private static function canonicalCheckExpression(string $sql): string
    {
        $sql = Readiness::canonical($sql);
        do {
            $before = $sql;
            if (self::wrapsWholeExpression($sql)) {
                $sql = substr($sql, 1, -1);
            }
        } while ($sql !== $before);

        return preg_replace_callback('/\(([^()]+)\)/', static function (array $match): string {
            $inner = $match[1];
            // A pair around one comparison is redundant. Do not remove pairs
            // containing boolean grouping, arithmetic, or nested expressions.
            if (preg_match('/\A(?:[a-z0-9_\.]+|\'[^\']*\'|"[^"]*"|null|true|false)'
                . '(?:=|<>|<=|>=|<|>)'
                . '(?:[a-z0-9_\.]+|\'[^\']*\'|"[^"]*"|null|true|false)\z/i', $inner)) {
                return $inner;
            }
            return $match[0];
        }, $sql) ?? throw new RuntimeException('STOP_CHECK_CANONICALIZATION');
    }

    private static function wrapsWholeExpression(string $sql): bool
    {
        if (strlen($sql) < 2 || $sql[0] !== '(' || substr($sql, -1) !== ')') return false;
        $depth = 0;
        for ($i = 0, $length = strlen($sql); $i < $length - 1; $i++) {
            if ($sql[$i] === '(') $depth++;
            if ($sql[$i] === ')' && --$depth === 0) return false;
        }
        return true;
    }
}
