<?php
namespace CryptoPaymentRuntime\Quote;

use DateTimeImmutable;
use CryptoPaymentCore\Quote\Quote;

interface QuoteStore {
    public function save(Quote $quote, string $idempotencyKey, string $requestHash): void;

    public function findById(string $quoteId): ?Quote;

    /** @return array{request_hash:string,quote:Quote}|null */
    public function findByIdempotencyKey(string $idempotencyKey): ?array;

    public function consumedPaymentId(string $quoteId): ?string;

    /**
     * @return consumed|already_consumed_same|already_consumed_other|expired|not_found
     */
    public function consume(string $quoteId, string $paymentId, DateTimeImmutable $now): string;
}
