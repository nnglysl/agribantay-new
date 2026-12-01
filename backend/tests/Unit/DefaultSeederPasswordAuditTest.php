<?php

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../scripts/security/check-default-seeder-passwords.php';

class DefaultSeederPasswordAuditTest extends TestCase
{
    public function test_audit_handles_multiple_batches_salted_hashes_and_unknown_values_without_mutation_or_identifiers(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, role TEXT, status TEXT, password TEXT, email TEXT)');
        $candidate = bin2hex(random_bytes(24));
        $hash = password_hash($candidate, PASSWORD_BCRYPT, ['cost' => 4]);
        $statement = $db->prepare('INSERT INTO users VALUES (?, ?, ?, ?, ?)');
        for ($id = 1; $id <= 501; $id++) {
            $statement->execute([$id, 'farm_owner', 'active', $hash, 'synthetic-'.$id.'@example.invalid']);
        }
        $statement->execute([502, 'admin', 'inactive', password_hash($candidate, PASSWORD_BCRYPT, ['cost' => 4]), 'staff@example.invalid']);
        $statement->execute([503, 'private-name@example.invalid', 'private-status', $hash, 'unknown@example.invalid']);
        $statement->execute([504, 'vet', 'active', password_hash(bin2hex(random_bytes(20)), PASSWORD_BCRYPT, ['cost' => 4]), 'other@example.invalid']);
        $statement->execute([505, 'admin', 'active', 'unsupported-fixture-hash', 'invalid@example.invalid']);
        $before = $db->query('SELECT * FROM users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $summary = \DefaultSeederPasswordAudit::run($db, $candidate);
        $this->assertSame(['checked' => 505, 'matches' => 503, 'unverifiable' => 1,
            'groups' => ['admin/inactive' => 1, 'farm_owner/active' => 501, 'other/other' => 1]], $summary);
        $this->assertSame($before, $db->query('SELECT * FROM users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
        $this->assertFalse($db->inTransaction());
        $this->assertSame(1, (int) $db->query('PRAGMA query_only')->fetchColumn());
        $json = json_encode($summary);
        foreach ([$candidate, $hash, '@example.invalid', 'password', 'email'] as $sensitive) $this->assertStringNotContainsString($sensitive, $json);
    }

    public function test_empty_candidate_is_rejected_before_beginning_a_transaction(): void
    {
        $db = new PDO('sqlite::memory:');
        $this->expectException(\InvalidArgumentException::class);
        \DefaultSeederPasswordAudit::run($db, '');
    }

    public function test_query_failure_rolls_back_and_does_not_return_a_partial_report(): void
    {
        $db = new PDO('sqlite::memory:');
        try { \DefaultSeederPasswordAudit::run($db, 'synthetic-test-candidate'); $this->fail('Expected absent schema failure.'); }
        catch (\PDOException) { $this->assertFalse($db->inTransaction()); }
    }

    public function test_empty_table_returns_zero_counts_and_the_connection_remains_read_only(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, role TEXT, status TEXT, password TEXT)');
        $this->assertSame(['checked' => 0, 'matches' => 0, 'unverifiable' => 0, 'groups' => []],
            \DefaultSeederPasswordAudit::run($db, 'synthetic-candidate'));
        $this->expectException(\PDOException::class);
        $db->exec("INSERT INTO users VALUES (1, 'admin', 'active', 'synthetic')");
    }

    public function test_mysql_path_requests_a_read_only_transaction_and_rolls_back_without_candidate_in_sql(): void
    {
        $db = $this->createMock(PDO::class);
        $db->method('inTransaction')->willReturn(false);
        $db->method('getAttribute')->with(PDO::ATTR_DRIVER_NAME)->willReturn('mysql');
        $db->method('setAttribute')->willReturn(true);
        $db->expects($this->once())->method('exec')->with('SET TRANSACTION READ ONLY')->willReturn(0);
        $db->expects($this->once())->method('beginTransaction')->willReturn(true);
        $db->expects($this->once())->method('rollBack')->willReturn(true);
        $statement = $this->createMock(\PDOStatement::class);
        $statement->expects($this->once())->method('execute')->with([0])->willReturn(true);
        $statement->method('fetchAll')->willReturn([]);
        $db->expects($this->once())->method('prepare')
            ->with('SELECT id, role, status, password FROM users WHERE id > ? ORDER BY id LIMIT 250')->willReturn($statement);
        $this->assertSame(0, \DefaultSeederPasswordAudit::run($db, 'synthetic-candidate')['checked']);
    }
}
