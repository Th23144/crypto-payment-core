<?php
namespace CryptoPaymentCore\Contracts;

use DateTimeImmutable;

interface Clock {
    public function now(): DateTimeImmutable;
}
