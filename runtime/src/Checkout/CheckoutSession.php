<?php
namespace CryptoPaymentRuntime\Checkout;

use DateTimeImmutable;

final class CheckoutSession {
    public function __construct(
        public readonly string $id,
        public readonly string $publicToken,
        public readonly string $paymentId,
        public readonly ?string $label,
        public readonly ?string $message,
        public readonly ?string $memo,
        public readonly DateTimeImmutable $createdAt,
        public readonly DateTimeImmutable $expiresAt
    ) {
        if(!preg_match('/^checkout_[a-f0-9]{24}$/',$id)) throw new \InvalidArgumentException('Invalid checkout session id.');
        if(!preg_match('/^[A-Za-z0-9_-]{32,128}$/',$publicToken)) throw new \InvalidArgumentException('Invalid checkout public token.');
        if($paymentId==='') throw new \InvalidArgumentException('Checkout session requires payment id.');
        if($expiresAt<=$createdAt) throw new \InvalidArgumentException('Checkout session expiry must follow creation.');
    }

    public function isExpired(DateTimeImmutable $now):bool {
        return $now>$this->expiresAt;
    }
}
