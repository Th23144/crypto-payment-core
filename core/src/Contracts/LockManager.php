<?php
namespace CryptoPaymentCore\Contracts;

interface LockManager {
    /** @return mixed */
    public function synchronized(string $scope, callable $callback);
}
