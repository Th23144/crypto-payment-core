<?php
namespace CryptoPaymentRuntime\Lock;

use CryptoPaymentCore\Contracts\LockManager;
use PDO;

/**
 * Cross-process scoped lock + SQLite transaction.
 * Provider/network calls remain outside this lock because the Core performs
 * verification between its preflight and settlement critical sections.
 */
final class SqliteTransactionalLockManager implements LockManager {
    public function __construct(private readonly string $directory, private readonly PDO $pdo) {
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Could not create lock directory.');
        }
    }

    public function synchronized(string $scope, callable $callback) {
        $file = $this->directory . '/' . hash('sha256', $scope) . '.lock';
        $handle = fopen($file, 'c+');
        if ($handle === false) throw new \RuntimeException('Could not open lock file.');
        try {
            if (!flock($handle, LOCK_EX)) throw new \RuntimeException('Could not acquire lock.');
            $started = false;
            try {
                if (!$this->pdo->inTransaction()) {
                    $this->pdo->beginTransaction();
                    $started = true;
                }
                $result = $callback();
                if ($started && $this->pdo->inTransaction()) $this->pdo->commit();
                return $result;
            } catch (\Throwable $e) {
                if ($started && $this->pdo->inTransaction()) $this->pdo->rollBack();
                throw $e;
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }
}
