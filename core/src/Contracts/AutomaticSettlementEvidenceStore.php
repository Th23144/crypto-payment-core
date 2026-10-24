<?php
namespace CryptoPaymentCore\Contracts;

/**
 * Trusted local audit source, read inside the SAME payment settlement lock.
 * Browser/user supplied verification decisions are never accepted as proof.
 */
interface AutomaticSettlementEvidenceStore {
    /** @return array<string,mixed>|null */
    public function findByEventId(string $eventId): ?array;
}
