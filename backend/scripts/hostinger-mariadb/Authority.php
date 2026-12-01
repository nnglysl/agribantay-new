<?php

namespace AgriBantay\HostingerMariaDb;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/** A grant for one candidate migration, scoped to one identified CLI connection. */
final class Authority
{
    private static ?array $grant = null;

    public static function activate(array $identity, array $approval, string $signature, string $publicKeyPem,
        string $manifestDigest, string $priorCheckpointDigest): void
    {
        $unit = $approval['unit'] ?? null;
        if (PHP_SAPI !== 'cli' || self::$grant !== null || !in_array($unit, [3, 4, 5, 6], true)) {
            throw new RuntimeException('STOP_AUTHORITY_SCOPE');
        }
        Contract::verifyApproval($approval, $signature, $publicKeyPem, $unit, $manifestDigest, $priorCheckpointDigest);
        Contract::checkIdentity($identity, $approval);
        self::$grant = ['identity' => $identity, 'unit' => $unit, 'nonce' => $approval['nonce']];
    }

    public static function clear(): void
    {
        self::$grant = null;
    }

    public static function assertActiveConnection(): bool
    {
        if (self::$grant === null) {
            return false;
        }
        if (PHP_SAPI !== 'cli' || !in_array(self::$grant['unit'], [3, 4, 5, 6], true)) {
            throw new RuntimeException('STOP_AUTHORITY_SCOPE');
        }
        $db = DB::connection();
        $row = $db->selectOne('SELECT DATABASE() AS database_name, VERSION() AS version, CURRENT_USER() AS account, @@server_id AS server_id');
        $expected = self::$grant['identity'];
        if ($db->getDatabaseName() !== Contract::DATABASE || $row->database_name !== $expected['database']
            || $row->version !== $expected['version'] || $row->account !== $expected['current_user']
            || (int) $row->server_id !== $expected['server_id']) {
            throw new RuntimeException('STOP_AUTHORITY_CONNECTION');
        }
        return true;
    }
}
