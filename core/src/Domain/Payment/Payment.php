<?php
namespace CryptoPaymentCore\Domain\Payment;

use CryptoPaymentCore\Domain\Invoice\Invoice;

final class Payment {
    public function __construct(
        private readonly string $id,
        private readonly string $externalReference,
        private readonly Invoice $invoice
    ) {
        if ($id === '' || $externalReference === '') {
            throw new \InvalidArgumentException('Payment ID and external reference are required.');
        }
    }

    public function id(): string { return $this->id; }
    public function externalReference(): string { return $this->externalReference; }
    public function invoice(): Invoice { return $this->invoice; }
    public function status(): string { return $this->invoice->status(); }
}
