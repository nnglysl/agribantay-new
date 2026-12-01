<?php

declare(strict_types=1);

/** Standalone CLI: intentionally does not bootstrap Laravel or read .env. */
final class DefaultSeederPasswordAudit
{
    public static function run(PDO $connection, string $candidate): array
    {
        if ($candidate === '' || strlen($candidate) > 1024 || $connection->inTransaction()) {
            throw new InvalidArgumentException('A candidate and a dedicated connection are required.');
        }

        $connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $driver = $connection->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql') {
            $connection->exec('SET TRANSACTION READ ONLY');
        } elseif ($driver === 'sqlite') {
            $connection->exec('PRAGMA query_only = ON');
        } else {
            throw new InvalidArgumentException('Unsupported audit connection.');
        }

        $connection->beginTransaction();
        try {
            $summary = ['checked' => 0, 'matches' => 0, 'unverifiable' => 0, 'groups' => []];
            $lastId = 0;
            do {
                $statement = $connection->prepare('SELECT id, role, status, password FROM users WHERE id > ? ORDER BY id LIMIT 250');
                $statement->execute([$lastId]);
                $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    $lastId = (int) $row['id'];
                    $summary['checked']++;
                    $hash = (string) ($row['password'] ?? '');
                    if (password_get_info($hash)['algo'] === null) {
                        $summary['unverifiable']++;
                        continue;
                    }
                    if (! password_verify($candidate, $hash)) {
                        continue;
                    }
                    $summary['matches']++;
                    // Never echo arbitrary database values, IDs, identities or hashes.
                    $role = in_array($row['role'], ['super_admin', 'admin', 'vet', 'farm_owner'], true)
                        ? $row['role'] : 'other';
                    $status = in_array($row['status'], ['active', 'inactive', 'deactivated'], true)
                        ? $row['status'] : 'other';
                    $group = $role.'/'.$status;
                    $summary['groups'][$group] = ($summary['groups'][$group] ?? 0) + 1;
                }
            } while (count($rows) === 250);
            ksort($summary['groups']);

            return $summary;
        } finally {
            $connection->rollBack();
        }
    }

    public static function main(array $arguments): int
    {
        if ($arguments !== ['--stdin'] || PHP_SAPI !== 'cli') {
            fwrite(STDERR, "Usage: php scripts/security/check-default-seeder-passwords.php --stdin\nSupply protected JSON on stdin; see backend/README.md.\n");
            return 1;
        }

        try {
            $input = stream_get_contents(STDIN, 65537);
            if (strlen($input) > 65536) {
                throw new InvalidArgumentException('Input too large.');
            }
            $settings = json_decode($input, true, 16, JSON_THROW_ON_ERROR);
            foreach (['dsn', 'username', 'password', 'candidate'] as $field) {
                if (! isset($settings[$field]) || ! is_string($settings[$field])) {
                    throw new InvalidArgumentException('Invalid input.');
                }
            }
            // Operational execution is MySQL/MariaDB only; SQLite is used by unit tests.
            if (! str_starts_with($settings['dsn'], 'mysql:') || $settings['candidate'] === '') {
                throw new InvalidArgumentException('Explicit MySQL connection and candidate required.');
            }
            $connection = new PDO($settings['dsn'], $settings['username'], $settings['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 10,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            $summary = self::run($connection, $settings['candidate']);
            fwrite(STDOUT, json_encode($summary, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)."\n");

            return $summary['matches'] > 0 || $summary['unverifiable'] > 0 ? 2 : 0;
        } catch (Throwable) {
            // Driver errors can contain DSNs/usernames; never print exception details.
            fwrite(STDERR, "Audit failed; no complete result is available. Check input, read-only access and schema privately.\n");
            return 1;
        }
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    exit(DefaultSeederPasswordAudit::main(array_slice($argv, 1)));
}
