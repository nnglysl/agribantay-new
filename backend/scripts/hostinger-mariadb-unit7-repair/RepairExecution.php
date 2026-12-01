<?php

declare(strict_types=1);

namespace AgriBantay\HostingerMariaDbUnit7Repair;

use App\Services\PoultryHouseFoundationReadiness as Readiness;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\Facades\Facade;
use PDO;
use RuntimeException;

/** Exact Unit-7-only DDL with independent truthful checkpointing. */
final class RepairExecution
{
    private const MAX_ROWS = 100000;
    private const MAX_BYTES = 268435456;
    private const MAX_ROW_BYTES = 2097152;

    /** @return array<string,mixed> */
    public function inspect(PDO $pdo, string $endpoint, array $approval): array
    {
        $identity = $pdo->query('SELECT DATABASE() database_name, VERSION() version, CURRENT_USER() creator, @@server_id server_id, @@port port, @@foreign_key_checks fk, @@check_constraint_checks checks_enabled, @@innodb_strict_mode innodb_strict, @@autocommit autocommit_enabled, @@SESSION.sql_mode modes')->fetch(PDO::FETCH_ASSOC);
        if (! $identity || (int) $identity['fk'] !== 1 || (int) $identity['checks_enabled'] !== 1 || (int) $identity['innodb_strict'] !== 1
            || (int) $identity['autocommit_enabled'] !== 1 || ! str_contains((string) $identity['modes'], 'STRICT_TRANS_TABLES') || str_contains((string) $identity['modes'], 'ORACLE')) {
            throw new RuntimeException('STOP_REPAIR_ENFORCEMENT');
        }
        RepairContract::identity(['database' => $identity['database_name'], 'endpoint' => $endpoint, 'port' => (int) $identity['port'],
            'server_id' => (int) $identity['server_id'], 'creator' => $identity['creator'], 'version' => $identity['version']], $approval);
        $this->requireGrants($pdo);
        $this->requireHistory($pdo);
        $this->requireFoundation($pdo, $approval['trigger_definer']);
        return $identity;
    }

    private function requireGrants(PDO $pdo): void
    {
        $grants = $pdo->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
        $needed = ['CREATE ROUTINE', 'ALTER ROUTINE', 'EXECUTE', 'SELECT'];
        $all = implode("\n", $grants);
        foreach ($needed as $privilege) {
            if (! str_contains(strtoupper($all), $privilege) && ! str_contains(strtoupper($all), 'ALL PRIVILEGES')) {
                throw new RuntimeException('STOP_REPAIR_CREATOR_GRANT');
            }
        }
    }

    private function requireHistory(PDO $pdo): void
    {
        $rows = $pdo->query('SELECT migration FROM migrations ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        $expected = RepairContract::migrations();
        $mysql = ['2026_11_01_000000_create_poultry_house_inventory_foundation', '2026_11_01_000100_add_house_context_to_device_assignment_events',
            '2026_11_01_000200_add_house_assignment_to_sensors', '2026_11_01_000300_add_house_provenance_to_monitoring_history'];
        if (array_intersect($rows, $mysql) || count(array_intersect($rows, $expected)) !== 6) throw new RuntimeException('STOP_REPAIR_HISTORY');
        foreach ($expected as $migration) if (count(array_filter($rows, fn ($row) => $row === $migration)) !== 1) throw new RuntimeException('STOP_REPAIR_HISTORY');
    }

    private function requireFoundation(PDO $pdo, string $definer): void
    {
        if ($pdo->prepare('SELECT ROUTINE_NAME FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE() AND ROUTINE_NAME=?')->execute([RepairContract::PROCEDURE]) === false) {
            throw new RuntimeException('STOP_REPAIR_METADATA');
        }
        $routine = $pdo->prepare('SELECT ROUTINE_NAME FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE() AND ROUTINE_NAME=?');
        $routine->execute([RepairContract::PROCEDURE]);
        if ($routine->fetchColumn()) throw new RuntimeException('STOP_REPAIR_PROCEDURE_EXISTS');
        $manifest = Readiness::manifest();
        $tables = $pdo->query('SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach (['users', 'farms', 'sensors', 'sensor_readings', 'alert_history', 'device_assignment_events', 'poultry_houses', 'poultry_house_initializations'] as $table) {
            if (($tables[$table] ?? '') !== 'InnoDB') throw new RuntimeException('STOP_REPAIR_TABLE');
        }
        $columns = $pdo->query('SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()')->fetchAll(PDO::FETCH_ASSOC);
        $seen = [];
        foreach ($columns as $column) $seen[$column['TABLE_NAME']][$column['COLUMN_NAME']] = true;
        foreach ($manifest['columns'] + ['poultry_houses' => ['id','farm_id','house_number','status','creation_request_id','deactivated_at','reactivated_at','created_at','updated_at'],
            'poultry_house_initializations' => ['id','farm_id','operation_id','source','initial_house_count','verification_reference','manifest_sha256','verified_by','verifier_role','completed_at']] as $table => $names) {
            foreach ($names as $name) if (! isset($seen[$table][$name])) throw new RuntimeException('STOP_REPAIR_COLUMN');
        }
        foreach ($manifest['triggers'] as $name => [$table, $event]) {
            $q = $pdo->prepare('SELECT EVENT_OBJECT_TABLE,EVENT_MANIPULATION,ACTION_TIMING,ACTION_STATEMENT,DEFINER FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME=?');
            $q->execute([$name]); $row = $q->fetch(PDO::FETCH_ASSOC);
            $contract = Readiness::triggerContract('mariadb')[$name] ?? null;
            if (! $row || ! $contract || $row['EVENT_OBJECT_TABLE'] !== $table || $row['EVENT_MANIPULATION'] !== $event || $row['ACTION_TIMING'] !== 'BEFORE'
                || $row['DEFINER'] !== $definer || hash('sha256', Readiness::canonical($row['ACTION_STATEMENT'])) !== $contract[2]) throw new RuntimeException('STOP_REPAIR_TRIGGER');
        }
        foreach ($manifest['checks'] as $name => [$expected]) {
            $q = $pdo->prepare('SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME=?');
            $q->execute([$name]); $actual = $q->fetchColumn();
            if ($actual === false || $this->canonicalCheck((string) $actual) !== $this->canonicalCheck($expected)) throw new RuntimeException('STOP_REPAIR_CHECK');
        }
        $json = $pdo->prepare('SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME=?');
        $json->execute(['measurement_context']);
        if ($json->fetchColumn() === false) throw new RuntimeException('STOP_REPAIR_CHECK');
        foreach ($manifest['indexes'] as $name => [$table, $expected, $unique]) {
            $q = $pdo->prepare('SELECT COLUMN_NAME,NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=? ORDER BY SEQ_IN_INDEX');
            $q->execute([$table, $name]); $rows = $q->fetchAll(PDO::FETCH_ASSOC);
            if (implode(',', array_column($rows, 'COLUMN_NAME')) !== $expected || array_unique(array_column($rows, 'NON_UNIQUE')) !== [$unique ? 0 : 1]) throw new RuntimeException('STOP_REPAIR_INDEX');
        }
        foreach ($manifest['foreign_keys'] as $name => [$table, $expected, $parent, $references]) {
            $q = $pdo->prepare('SELECT TABLE_NAME,COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME=? ORDER BY ORDINAL_POSITION');
            $q->execute([$name]); $rows = $q->fetchAll(PDO::FETCH_ASSOC);
            if (! $rows || array_unique(array_column($rows, 'TABLE_NAME')) !== [$table] || implode(',', array_column($rows, 'COLUMN_NAME')) !== $expected
                || array_unique(array_column($rows, 'REFERENCED_TABLE_NAME')) !== [$parent] || implode(',', array_column($rows, 'REFERENCED_COLUMN_NAME')) !== $references) throw new RuntimeException('STOP_REPAIR_FOREIGN_KEY');
            $rules = $pdo->prepare('SELECT DELETE_RULE,UPDATE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME=?');
            $rules->execute([$name]); $rule = $rules->fetch(PDO::FETCH_ASSOC);
            if (! $rule || $rule['DELETE_RULE'] !== 'RESTRICT' || $rule['UPDATE_RULE'] !== 'RESTRICT') throw new RuntimeException('STOP_REPAIR_FOREIGN_KEY');
        }
    }

    /** @return array<string,string> */
    public function snapshot(PDO $pdo): array
    {
        $out = []; $rows = 0; $bytes = 0;
        foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
            if (! preg_match('/\A[a-z_][a-z0-9_]*\z/D', $table)) throw new RuntimeException('STOP_REPAIR_IDENTIFIER');
            $columns = $pdo->query('SHOW COLUMNS FROM `'.$table.'`')->fetchAll(PDO::FETCH_COLUMN);
            if (! $columns || array_filter($columns, fn ($column) => ! preg_match('/\A[a-z_][a-z0-9_]*\z/D', $column))) throw new RuntimeException('STOP_REPAIR_IDENTIFIER');
            $out[$table] = $this->tableDigest($pdo, $table, $columns, $rows, $bytes);
        }
        ksort($out); return $out;
    }

    private function tableDigest(PDO $pdo, string $table, array $columns, int &$rows, int &$bytes): string
    {
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false); $statement = null;
        try {
            $statement = $pdo->query('SELECT `'.implode('`,`', $columns).'` FROM `'.$table.'`'); $hashes = [];
            while (($row = $statement->fetch(PDO::FETCH_NUM)) !== false) {
                $serial = serialize($row); $rows++; $bytes += strlen($serial);
                if ($rows > self::MAX_ROWS || $bytes > self::MAX_BYTES || strlen($serial) > self::MAX_ROW_BYTES) throw new RuntimeException('STOP_REPAIR_SNAPSHOT_BUDGET');
                $hashes[] = hash('sha256', $serial);
            }
            sort($hashes, SORT_STRING); return hash('sha256', serialize($hashes));
        } finally {
            $statement?->closeCursor(); $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        }
    }

    public function createAndVerify(PDO $pdo, array $before, array $journal, array $approval, array $connection): void
    {
        $pdo->exec(Readiness::auditProcedureSql('mariadb'));
        if ($this->journal($pdo) !== $journal || $this->snapshot($pdo) !== $before) throw new RuntimeException('STOP_REPAIR_PRESERVATION');
        $q = $pdo->prepare('SELECT ROUTINE_DEFINITION,SECURITY_TYPE,SQL_DATA_ACCESS,DEFINER FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE() AND ROUTINE_NAME=?');
        $q->execute([RepairContract::PROCEDURE]); $routine = $q->fetch(PDO::FETCH_ASSOC);
        $expected = Readiness::auditProcedureSql('mariadb');
        if (! $routine || $routine['SECURITY_TYPE'] !== 'DEFINER' || $routine['SQL_DATA_ACCESS'] !== 'READS SQL DATA' || $routine['DEFINER'] !== $approval['trigger_definer']
            || Readiness::canonical($routine['ROUTINE_DEFINITION']) !== Readiness::canonical(substr($expected, strpos($expected, 'BEGIN')))) throw new RuntimeException('STOP_REPAIR_PROCEDURE');
        $call = $pdo->query('CALL '.RepairContract::PROCEDURE.'()'); $audit = $call->fetch(PDO::FETCH_ASSOC);
        while ($call->nextRowset()) {} $call->closeCursor();
        if (! $audit || (int) $audit['safeguards_ok'] !== 1 || $audit['contract_id'] !== Readiness::contractId('mariadb')) throw new RuntimeException('STOP_REPAIR_AUDIT');
        $this->requireRuntimeReadiness($pdo, $connection);
    }

    /** Verify with the exact connection used for repair, never a hidden .env fallback. */
    private function requireRuntimeReadiness(PDO $pdo, array $connection): void
    {
        $old = Facade::getFacadeApplication(); $capsule = new Manager; $capsule->addConnection($connection); $db = $capsule->getConnection(); $db->setPdo($pdo);
        $container = $capsule->getContainer(); $container->instance('db', $capsule->getDatabaseManager()); $container->bind('db.schema', fn () => $db->getSchemaBuilder());
        Facade::clearResolvedInstances(); Facade::setFacadeApplication($container);
        try { if (! ((new Readiness)->inspect()['ready'] ?? false)) throw new RuntimeException('STOP_REPAIR_RUNTIME_READINESS'); }
        finally { Facade::clearResolvedInstances(); Facade::setFacadeApplication($old); }
    }

    /** @return list<array<string,mixed>> */
    public function journal(PDO $pdo): array
    {
        return $pdo->query('SELECT id,migration,batch FROM migrations ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    }

    /** MariaDB can discard redundant CHECK grouping parentheses. */
    private function canonicalCheck(string $sql): string
    {
        $sql = Readiness::canonical($sql);
        do { $before = $sql; if ($this->wrapsWholeExpression($sql)) $sql = substr($sql, 1, -1); } while ($before !== $sql);
        return preg_replace_callback('/\(([^()]+)\)/', static function (array $match): string {
            $inner = $match[1];
            return preg_match('/\A(?:[a-z0-9_\.]+|\'[^\']*\'|"[^"]*"|null|true|false)(?:=|<>|<=|>=|<|>)(?:[a-z0-9_\.]+|\'[^\']*\'|"[^"]*"|null|true|false)\z/i', $inner) ? $inner : $match[0];
        }, $sql) ?? throw new RuntimeException('STOP_REPAIR_CHECK');
    }

    private function wrapsWholeExpression(string $sql): bool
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
