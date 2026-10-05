<?php
namespace CryptoPaymentCore\Contracts;

use CryptoPaymentCore\Domain\Payment\Payment;

interface PaymentRepository {
    public function findById(string $paymentId): ?Payment;
    public function findByExternalReference(string $externalReference): ?Payment;
    public function save(Payment $payment): void;
}
