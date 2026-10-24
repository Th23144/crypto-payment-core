<?php
namespace CryptoPaymentRuntime\Lock;

use CryptoPaymentCore\Contracts\AtomicSettlementLockManager;
use PDO;

/**
 * SQLite-only atomic settlement lock. Uses the SAME per-payment lock-file
 * naming convention as SqliteTransactionalLockManager, but acquires the
 * SQLite write reservation at the start (BEGIN IMMEDIATE) to prevent a
 * read-then-write SQLite lock-upgrade race across different payments.
 *
 * All repositories and outbox MUST share this exact PDO connection.
 * No remote provider I/O is permitted inside the callback.
 */
final class SqliteImmediateSettlementLockManager implements AtomicSettlementLockManager {
    public function __construct(
        private readonly string $directory,
        private readonly PDO $pdo
    ) {
        if (!is_dir($directory) && !mkdir($directory,0700,true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create private settlement lock directory.');
        }
    }

    public function synchronized(string $scope, callable $callback) {
        if($this->pdo->inTransaction()) {
            throw new \RuntimeException('Nested automatic settlement transactions are forbidden.');
        }
        $file=$this->directory.'/'.hash('sha256',$scope).'.lock';
        $handle=@fopen($file,'c+');
        if($handle!==false) {
            @chmod($file,0666); // Existing runtime shares lock files across CLI/web Unix users.
        } else {
            $handle=@fopen($file,'r');
        }
        if($handle===false)throw new \RuntimeException('Cannot access payment settlement lock.');
        try {
            if(!flock($handle,LOCK_EX))throw new \RuntimeException('Could not acquire payment settlement lock.');
            try {
                $this->pdo->exec('BEGIN IMMEDIATE');
                try {
                    $result=$callback();
                    $this->pdo->exec('COMMIT');
                    return $result;
                } catch(\Throwable $e) {
                    if($this->pdo->inTransaction())$this->pdo->exec('ROLLBACK');
                    throw $e;
                }
            } finally {
                flock($handle,LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }
}
