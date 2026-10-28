<?php
require_once dirname(__DIR__) . '/autoload.php';

use CryptoPaymentRuntime\Database\SqliteDatabase;

if (!extension_loaded('pdo_sqlite')) {
    fwrite(STDERR, "FAIL  pdo_sqlite required for legacy migration rollback test\n");
    exit(1);
}

function migrationAssert(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
    echo "PASS  $message\n";
}
function migrationSchema(PDO $pdo): string {
    return (string)$pdo->query(
        "SELECT sql FROM sqlite_master WHERE type='table' AND name='receiving_addresses'"
    )->fetchColumn();
}
function migrationRows(PDO $pdo): array {
    return $pdo->query(
        'SELECT * FROM receiving_addresses ORDER BY address_id'
    )->fetchAll(PDO::FETCH_ASSOC);
}

$dir = sys_get_temp_dir() . '/cpc-legacy-migration-' . bin2hex(random_bytes(8));
if (!mkdir($dir, 0700)) throw new RuntimeException('Cannot create temporary test directory.');
$path = $dir . '/legacy.sqlite';

try {
    $db = new SqliteDatabase($path);
    // A real legacy three-column UNIQUE table, with a non-unique index under
    // the historical index name. This lets the rebuild reach its final
    // CREATE UNIQUE INDEX, which fails on intentionally duplicated assignments.
    $db->pdo->exec(<<<'SQL'
CREATE TABLE receiving_addresses (
 address_id TEXT PRIMARY KEY,
 chain_code TEXT NOT NULL,
 asset_code TEXT NOT NULL,
 network_code TEXT NOT NULL,
 address TEXT NOT NULL,
 label TEXT NULL,
 status TEXT NOT NULL DEFAULT 'available',
 assigned_payment_id TEXT NULL,
 created_at TEXT NOT NULL,
 assigned_at TEXT NULL,
 retired_at TEXT NULL,
 UNIQUE(chain_code,asset_code,address)
);
CREATE INDEX idx_receiving_addresses_payment ON receiving_addresses(assigned_payment_id);
INSERT INTO receiving_addresses
 (address_id,chain_code,asset_code,network_code,address,label,status,assigned_payment_id,
 created_at,assigned_at,retired_at)
VALUES
 ('legacy-a','TRON','USDT','mainnet','41aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
  'original-label-a','assigned','same-payment','2026-09-20','2026-09-21',NULL),
 ('legacy-b','TRON','USDT','mainnet','41bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
  'original-label-b','assigned','same-payment','2026-09-22','2026-09-23','2026-09-24');
SQL);
    $original = migrationRows($db->pdo);
    $originalSchema = migrationSchema($db->pdo);
    $originalPaymentIndex = $db->pdo->query(
        "SELECT sql FROM sqlite_master WHERE type='index' AND name='idx_receiving_addresses_payment'"
    )->fetchColumn();
    migrationAssert(count($original) === 2, 'legacy fixture retains two original addresses');

    $threw = false;
    try {
        $db->migrate();
    } catch (PDOException $e) {
        if (($e->errorInfo[0] ?? null) !== '23000' ||
            !str_contains($e->getMessage(), 'UNIQUE constraint failed: receiving_addresses.assigned_payment_id')) {
            throw $e;
        }
        $threw = true;
    }
    migrationAssert($threw, 'duplicate assignment triggers a failure inside legacy table rebuild');
    migrationAssert(!$db->pdo->inTransaction(), 'failed rebuild leaves no PDO transaction open');

    // Check the ORIGINAL live connection before closing it. A manual BEGIN
    // IMMEDIATE is invisible to PDO::inTransaction(), and disconnecting would
    // silently roll it back, masking the original migration failure.
    migrationAssert(migrationSchema($db->pdo) === $originalSchema,
        'same PDO: failed rebuild restores the exact legacy schema');
    migrationAssert(migrationRows($db->pdo) === $original,
        'same PDO: failed rebuild preserves every column and timestamp');
    migrationAssert($db->pdo->query(
        "SELECT sql FROM sqlite_master WHERE type='index' AND name='idx_receiving_addresses_payment'"
    )->fetchColumn() === $originalPaymentIndex,
        'same PDO: failed rebuild restores the original non-unique assignment index');
    migrationAssert($db->pdo->query(
        "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='receiving_addresses_network_v2'"
    )->fetchColumn() == 0, 'same PDO: failed rebuild leaves no temporary v2 table');
    $db->pdo->beginTransaction();
    migrationAssert($db->pdo->inTransaction(), 'same PDO: a new tracked transaction starts after failure');
    $db->pdo->rollBack();
    migrationAssert($db->pdo->query('PRAGMA integrity_check')->fetchColumn() === 'ok',
        'same PDO: failed migration preserves SQLite integrity');

    // Fresh connection must observe the OLD complete table: not a half-renamed
    // v2 table, no lost assignments, no partial new index or phantom address.
    $reopened = new SqliteDatabase($path);
    $oldSchema = migrationSchema($reopened->pdo);
    migrationAssert(
        (bool)preg_match('/UNIQUE\s*\(\s*chain_code\s*,\s*asset_code\s*,\s*address\s*\)/i', $oldSchema),
        'failed rebuild preserves legacy three-column uniqueness'
    );
    migrationAssert(
        migrationRows($reopened->pdo) === $original,
        'failed rebuild preserves all legacy assignment data and timestamps'
    );
    migrationAssert(
        $reopened->pdo->query(
            "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='receiving_addresses_network_v2'"
        )->fetchColumn() == 0,
        'failed rebuild removes temporary v2 table'
    );
    unset($reopened);

    // Repair ONLY the deliberately invalid test fixture; never modify real
    // historical payments. Then retry and verify a clean durable migration.
    $db->pdo->exec(
        "UPDATE receiving_addresses SET assigned_payment_id='other-payment' WHERE address_id='legacy-b'"
    );
    $db->migrate();
    migrationAssert(!$db->pdo->inTransaction(), 'same PDO: successful retry commits PDO transaction');
    migrationAssert(
        (bool)preg_match('/UNIQUE\s*\(\s*chain_code\s*,\s*asset_code\s*,\s*network_code\s*,\s*address\s*\)/i',
            migrationSchema($db->pdo)),
        'successful retry installs network-scoped unique receiver constraint'
    );
    $expected = $original;
    $expected[1]['assigned_payment_id'] = 'other-payment';
    migrationAssert(migrationRows($db->pdo) === $expected, 'same PDO: successful retry preserves every address column');
    $indexes = $db->pdo->query('PRAGMA index_list(receiving_addresses)')->fetchAll(PDO::FETCH_ASSOC);
    $hasUniquePaymentIndex = false;
    foreach ($indexes as $index) {
        if ($index['name'] === 'idx_receiving_addresses_payment' && (int)$index['unique'] === 1) {
            $hasUniquePaymentIndex = true;
        }
    }
    migrationAssert($hasUniquePaymentIndex, 'successful retry restores unique payment assignment index');
    unset($db);
    $final = new SqliteDatabase($path);
    migrationAssert(migrationRows($final->pdo) === $expected, 'migration survives new connection');
    migrationAssert($final->pdo->query('PRAGMA integrity_check')->fetchColumn() === 'ok',
        'reopened migrated database passes SQLite integrity check');
    unset($final);
    echo "ALL LEGACY MIGRATION ROLLBACK TESTS PASSED\n";
} finally {
    foreach (glob($dir . '/*') ?: [] as $file) {
        if (is_file($file)) unlink($file);
    }
    rmdir($dir);
}
