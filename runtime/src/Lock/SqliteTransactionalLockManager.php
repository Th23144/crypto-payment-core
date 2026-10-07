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
    /** @var array<string,int> */
    private array $heldScopes = array();

    public function __construct(private readonly string $directory, private readonly PDO $pdo) {
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Could not create lock directory.');
        }
    }

    public function synchronized(string $scope, callable $callback) {
        if(isset($this->heldScopes[$scope])) {
            $this->heldScopes[$scope]++;
            try {
                return $callback();
            } finally {
                $this->heldScopes[$scope]--;
                if($this->heldScopes[$scope]===0)unset($this->heldScopes[$scope]);
            }
        }

        $file = $this->directory . '/' . hash('sha256', $scope) . '.lock';

        // Lock files carry no application data. CLI workers are sometimes run
        // under a different OS user than the HTTP process (for example root
        // cron + www-data API). Never let a file created by one worker poison
        // future locks for another user.
        $handle = @fopen($file, 'c+');
        if ($handle !== false) {
            @chmod($file, 0666);
        } else {
            // On Unix, flock(LOCK_EX) works on a read-only descriptor because
            // the advisory lock is attached to the open file description; we
            // never write through this handle.
            $handle = @fopen($file, 'r');
        }
        if ($handle === false) throw new \RuntimeException('Could not open lock file.');
        try {
            if (!flock($handle, LOCK_EX)) throw new \RuntimeException('Could not acquire lock.');
            $this->heldScopes[$scope]=1;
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
                unset($this->heldScopes[$scope]);
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }
}
