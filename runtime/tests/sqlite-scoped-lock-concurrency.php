<?php
require_once dirname(__DIR__) . '/autoload.php';

use CryptoPaymentRuntime\Database\SqliteDatabase;
use CryptoPaymentRuntime\Lock\SqliteTransactionalLockManager;

if (!extension_loaded('pdo_sqlite')) {
    fwrite(STDERR, "FAIL  pdo_sqlite required for cross-process lock test\n");
    exit(1);
}
function scopedAssert(bool $condition, string $reason): void {
    if (!$condition) throw new RuntimeException($reason);
    echo "PASS  $reason\n";
}
function scopedWait(string $file, float $timeout = 12.0): void {
    $deadline = microtime(true) + $timeout;
    while (!file_exists($file) && microtime(true) < $deadline) usleep(20000);
    if (!file_exists($file)) throw new RuntimeException('Timed out waiting for ' . basename($file));
}
function scopedCount(PDO $db, string $table): int {
    return (int)$db->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
}
function scopedPaymentStatus(PDO $db, string $id): string {
    $statement = $db->prepare('SELECT status FROM payments WHERE payment_id=?');
    $statement->execute([$id]);
    return (string)$statement->fetchColumn();
}

function scopedWorker(array $args): void {
    [$script, $flag, $dir, $id, $scenario] = $args;
    $db = new SqliteDatabase($dir . '/data.sqlite');
    $locks = new SqliteTransactionalLockManager($dir . '/locks', $db->pdo);
    $hash = str_repeat(($id === 'A' || $scenario === 'same-hash') ? 'a' : 'b', 64);
    $scope = $scenario === 'same-scope' ? 'payment:shared' : 'payment:' . $id;
    file_put_contents($dir . '/' . $id . '.ready', 'ready');
    try {
        $locks->synchronized($scope, static function() use($db, $dir, $id, $scenario, $hash): void {
            // The first read would create a stale WAL snapshot if the caller
            // began only a DEFERRED transaction without reserving a writer.
            if (scopedPaymentStatus($db->pdo, $id) !== 'waiting_payment') {
                throw new RuntimeException('unexpected starting payment state');
            }
            file_put_contents($dir . '/' . $id . '.entered', 'entered');
            if ($id === 'A') scopedWait($dir . '/A.release');
            $db->pdo->exec(
                "INSERT INTO outbox_events(event_name,payload_json,occurred_at) " .
                "VALUES('payment.confirmed','{}','2026-10-27T00:00:00Z')"
            );
            $idem = $db->pdo->prepare(
                'INSERT INTO idempotency_keys(idempotency_key,request_hash,payment_id,created_at) ' .
                'VALUES(?,?,?,?)'
            );
            $idem->execute(['idem-' . $id, $hash, $id, '2026-10-27T00:00:00Z']);
            $claim = $db->pdo->prepare(
                'INSERT INTO transactions(chain_code,tx_hash,payment_id,invoice_id,' .
                'token_code,token_decimals,amount_raw,from_address,to_address,' .
                'provider_payload_json,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)'
            );
            $claim->execute([
                'TRON', $hash, $id, 'inv-' . $id, 'USDT', 6, '1000000',
                '411111111111111111111111111111111111111111',
                '412222222222222222222222222222222222222222', '{}', '2026-10-27T00:00:00Z'
            ]);
            $update = $db->pdo->prepare(
                "UPDATE payments SET status='paid_confirmed',transaction_hash=? WHERE payment_id=?"
            );
            $update->execute([$hash, $id]);
            if ($scenario === 'injected-failure' && $id === 'A') {
                throw new RuntimeException('deliberate-rollback-after-all-writes');
            }
        });
        $result = 'COMMITTED';
    } catch (PDOException $e) {
        if ($scenario === 'same-hash' && $id === 'B' &&
            str_contains($e->getMessage(), 'UNIQUE constraint failed')) {
            $result = 'DUPLICATE_ROLLED_BACK';
        } else {
            throw $e;
        }
    } catch (RuntimeException $e) {
        if ($scenario === 'injected-failure' && $id === 'A' &&
            $e->getMessage() === 'deliberate-rollback-after-all-writes') {
            $result = 'INJECTED_ROLLBACK';
        } else {
            throw $e;
        }
    }
    if ($db->pdo->inTransaction()) throw new RuntimeException('Worker leaked an open transaction');
    file_put_contents($dir . '/' . $id . '.done', $result);
}

if (($argv[1] ?? '') === '--worker') {
    try { scopedWorker($argv); exit(0); }
    catch (Throwable $e) {
        fwrite(STDERR, 'Worker error: ' . $e->getMessage() . "\n");
        exit(1);
    }
}

function scopedScenario(string $scenario): void {
    $dir = sys_get_temp_dir() . '/cpc-lock-concurrency-' . bin2hex(random_bytes(8));
    if (!mkdir($dir, 0700)) throw new RuntimeException('Cannot create worker fixture directory.');
    $children = [];
    $db = null;
    try {
        $db = new SqliteDatabase($dir . '/data.sqlite');
        $db->migrate();
        $insert = $db->pdo->prepare(
            'INSERT INTO payments(payment_id,external_reference,invoice_id,chain_code,token_code,' .
            'token_decimals,expected_amount_raw,receiver_address,fiat_currency,fiat_amount,' .
            'created_at,status,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        foreach (['A','B'] as $id) {
            $insert->execute([
                $id, 'order-' . $id, 'inv-' . $id, 'TRON', 'USDT', 6, '1000000',
                '412222222222222222222222222222222222222222',
                'USD', '1.00', '2026-10-27T00:00:00Z', 'waiting_payment', '2026-10-27T00:00:00Z'
            ]);
        }
        // Each worker uses a fresh PHP process, PDO connection and SQLite
        // transaction. This test cannot pass merely through mock locks.
        $start = static function(string $id) use($dir,$scenario): mixed {
            $spec = [
                0 => ['pipe','r'],
                1 => ['file', $dir . '/' . $id . '.stdout', 'w'],
                2 => ['file', $dir . '/' . $id . '.stderr', 'w']
            ];
            $process = proc_open([PHP_BINARY, __FILE__, '--worker', $dir, $id, $scenario], $spec, $pipes);
            if (!is_resource($process)) throw new RuntimeException('Failed to launch worker ' . $id);
            fclose($pipes[0]);
            return $process;
        };
        $children['A'] = $start('A');
        scopedWait($dir . '/A.entered');
        $children['B'] = $start('B');
        scopedWait($dir . '/B.ready');
        // Before A commits, B must NOT have reached its first read. This
        // catches the DEFERRED/WAL busy-snapshot race across different scopes.
        usleep(450000);
        $prematureBRead = file_exists($dir . '/B.entered');
        file_put_contents($dir . '/A.release', 'release');
        scopedWait($dir . '/A.done');
        scopedWait($dir . '/B.done');

        $exitA = proc_close($children['A']); unset($children['A']);
        $exitB = proc_close($children['B']); unset($children['B']);
        scopedAssert($exitA === 0 && $exitB === 0, $scenario . ': workers exited successfully');
        scopedAssert(!$prematureBRead, $scenario . ': B cannot read while A holds the SQLite writer');
        $doneA = trim((string)file_get_contents($dir . '/A.done'));
        $doneB = trim((string)file_get_contents($dir . '/B.done'));
        if ($scenario === 'same-hash') {
            scopedAssert($doneA === 'COMMITTED' && $doneB === 'DUPLICATE_ROLLED_BACK',
                'same hash: second claim rejected and rolled back');
            scopedAssert(scopedCount($db->pdo, 'transactions') === 1 &&
                scopedCount($db->pdo, 'idempotency_keys') === 1 &&
                scopedCount($db->pdo, 'outbox_events') === 1,
                'same hash: no second ledger claim or outbox event');
            scopedAssert(scopedPaymentStatus($db->pdo, 'B') === 'waiting_payment',
                'same hash: rejected payment remains unpaid');
        } elseif ($scenario === 'injected-failure') {
            scopedAssert($doneA === 'INJECTED_ROLLBACK' && $doneB === 'COMMITTED',
                'injected failure: first worker rolls back, second commits');
            scopedAssert(scopedCount($db->pdo, 'transactions') === 1 &&
                scopedCount($db->pdo, 'idempotency_keys') === 1 &&
                scopedCount($db->pdo, 'outbox_events') === 1,
                'injected failure: partial claim, idempotency and outbox removed');
            scopedAssert(scopedPaymentStatus($db->pdo, 'A') === 'waiting_payment' &&
                scopedPaymentStatus($db->pdo, 'B') === 'paid_confirmed',
                'injected failure: only committed payment changes status');
        } else {
            scopedAssert($doneA === 'COMMITTED' && $doneB === 'COMMITTED',
                $scenario . ': two independent workers commit');
            scopedAssert(scopedCount($db->pdo, 'transactions') === 2 &&
                scopedCount($db->pdo, 'idempotency_keys') === 2 &&
                scopedCount($db->pdo, 'outbox_events') === 2,
                $scenario . ': two claims, idempotency records and events persist once');
        }
    } finally {
        file_put_contents($dir . '/A.release', 'release');
        foreach ($children as $p) {
            if (is_resource($p)) {
                @proc_terminate($p);
                @proc_close($p);
            }
        }
        unset($db);
        foreach (glob($dir . '/locks/*') ?: [] as $file) if (is_file($file)) unlink($file);
        if (is_dir($dir . '/locks')) rmdir($dir . '/locks');
        foreach (glob($dir . '/*') ?: [] as $file) if (is_file($file)) unlink($file);
        rmdir($dir);
    }
}

foreach (['different-hash','same-hash','injected-failure','same-scope'] as $scenario) {
    scopedScenario($scenario);
}

// Nested locks are needed by API create-payment -> Core create-payment.
// The outer lock has already acquired SQLite's writer reservation, so the
// inner lock must reuse that PDO transaction rather than begin a new one.
$nested = new SqliteDatabase(':memory:');
$nested->migrate();
$nestedDir = sys_get_temp_dir() . '/cpc-nested-lock-' . bin2hex(random_bytes(8));
try {
    $locks = new SqliteTransactionalLockManager($nestedDir, $nested->pdo);
    $locks->synchronized('idempotency:outer', static function() use($locks,$nested): void {
        $nested->pdo->exec(
            "INSERT INTO outbox_events(event_name,payload_json,occurred_at) " .
            "VALUES('payment.created','{}','2026-10-27T00:00:00Z')"
        );
        $locks->synchronized('payment:inner', static function() use($nested): void {
            if (!$nested->pdo->inTransaction()) throw new RuntimeException('Nested lock lost transaction');
            $nested->pdo->exec(
                "INSERT INTO outbox_events(event_name,payload_json,occurred_at) " .
                "VALUES('payment.confirmed','{}','2026-10-27T00:00:00Z')"
            );
        });
    });
    scopedAssert(scopedCount($nested->pdo,'outbox_events') === 2 &&
        !$nested->pdo->inTransaction(), 'nested API/Core locks share one committed PDO transaction');
} finally {
    unset($nested);
    foreach (glob($nestedDir . '/*') ?: [] as $file) if (is_file($file)) unlink($file);
    if (is_dir($nestedDir)) rmdir($nestedDir);
}
echo "ALL SCOPED SQLITE LOCK CONCURRENCY TESTS PASSED\n";
