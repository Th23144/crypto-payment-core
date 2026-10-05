<?php
namespace CryptoPaymentRuntime\Lock;

use CryptoPaymentCore\Contracts\LockManager;

final class FileLockManager implements LockManager {
    public function __construct(private readonly string $directory) {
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
            try { return $callback(); }
            finally { flock($handle, LOCK_UN); }
        } finally {
            fclose($handle);
        }
    }
}
