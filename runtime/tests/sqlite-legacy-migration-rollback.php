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
        'SELECT address_id,address,assigned_payment_id,status,created_at,assigned_at,retired_at ' .
        'FROM receiving_addresses ORDER BY address_id'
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
 (address_id,chain_code,asset_code,network_code,address,status,assigned_payment_id,
 created_at,assigned_at,retired_at)
VALUES
 ('legacy-a','TRON','USDT','mainnet','41aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
  'assigned','same-payment','2026-09-20','2026-09-21',NULL),
 ('legacy-b','TRON','USDT','mainnet','41bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
  'assigned','same-payment','2026-09-22','2026-09-23',NULL);
SQL);
    $original = migrationRows($db->pdo);
    migrationAssert(count($original) === 2, 'legacy fixture retains two original addresses');

    $threw = false;
    try {
        $db->migrate();
    } catch (PDOException $e) {
        $threw = true;
    }
    migrationAssert($threw, 'duplicate assignment triggers a failure inside legacy table rebuild');
    migrationAssert(!$db->pdo->inTransaction(), 'failed rebuild leaves no PDO transaction open');
    unset($db);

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

    // Repair ONLY the deliberately invalid test fixture; never modify real
    // historical payments. Then retry and verify a clean durable migration.
    $reopened->pdo->exec(
        "UPDATE receiving_addresses SET assigned_payment_id='other-payment' WHERE address_id='legacy-b'"
    );
    $reopened->migrate();
    migrationAssert(!$reopened->pdo->inTransaction(), 'successful retry commits PDO transaction');
    migrationAssert(
        (bool)preg_match('/UNIQUE\s*\(\s*chain_code\s*,\s*asset_code\s*,\s*network_code\s*,\s*address\s*\)/i',
            migrationSchema($reopened->pdo)),
        'successful retry installs network-scoped unique receiver constraint'
    );
    $expected = $original;
    $expected[1]['assigned_payment_id'] = 'other-payment';
    migrationAssert(migrationRows($reopened->pdo) === $expected, 'successful retry preserves every address row');
    $indexes = $reopened->pdo->query('PRAGMA index_list(receiving_addresses)')->fetchAll(PDO::FETCH_ASSOC);
    $hasUniquePaymentIndex = false;
    foreach ($indexes as $index) {
        if ($index['name'] === 'idx_receiving_addresses_payment' && (int)$index['unique'] === 1) {
            $hasUniquePaymentIndex = true;
        }
    }
    migrationAssert($hasUniquePaymentIndex, 'successful retry restores unique payment assignment index');
    unset($reopened);
    $final = new SqliteDatabase($path);
    migrationAssert(migrationRows($final->pdo) === $expected, 'migration survives new connection');
    unset($final);
    echo "ALL LEGACY MIGRATION ROLLBACK TESTS PASSED\n";
} finally {
    foreach (glob($dir . '/*') ?: [] as $file) {
        if (is_file($file)) unlink($file);
    }
    rmdir($dir);
}
