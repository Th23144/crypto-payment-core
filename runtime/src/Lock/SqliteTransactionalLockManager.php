<?php
namespace CryptoPaymentRuntime\Lock;

use CryptoPaymentCore\Contracts\LockManager;
use PDO;

/**
 * Cross-process scoped locks + one outer SQLite transaction.
 *
 * Nested scopes are retained until the outermost transaction commits or rolls
 * back. This keeps file-lock visibility aligned with database visibility and
 * also permits same-scope re-entry in one request.
 *
 * Provider/network calls remain outside this lock because the Core performs
 * verification between its preflight and settlement critical sections.
 */
final class SqliteTransactionalLockManager implements LockManager {
    /** @var array<string,resource> */
    private array $heldScopes = array();

    /** @var list<string> */
    private array $acquisitionOrder = array();

    private int $depth = 0;

    public function __construct(private readonly string $directory, private readonly PDO $pdo) {
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Could not create lock directory.');
        }
    }

    public function synchronized(string $scope, callable $callback) {
        $outermost = $this->depth === 0;
        if (!isset($this->heldScopes[$scope])) {
            $this->acquire($scope);
        }

        $this->depth++;
        $started = false;
        try {
            if ($outermost && !$this->pdo->inTransaction()) {
                $this->pdo->beginTransaction();
                $started = true;
            }

            $result = $callback();

            if ($outermost && $started && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
            return $result;
        } catch (\Throwable $e) {
            if ($outermost && $started && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        } finally {
            $this->depth--;
            if ($outermost) {
                $this->releaseAll();
            }
        }
    }

    private function acquire(string $scope): void {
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
        if ($handle === false) {
            throw new \RuntimeException('Could not open lock file.');
        }
        if (!flock($handle, LOCK_EX)) {
            fclose($handle);
            throw new \RuntimeException('Could not acquire lock.');
        }

        $this->heldScopes[$scope] = $handle;
        $this->acquisitionOrder[] = $scope;
    }

    private function releaseAll(): void {
        for ($i=count($this->acquisitionOrder)-1; $i>=0; $i--) {
            $scope=$this->acquisitionOrder[$i];
            $handle=$this->heldScopes[$scope]??null;
            if (is_resource($handle)) {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
        }
        $this->heldScopes=array();
        $this->acquisitionOrder=array();
    }
}
