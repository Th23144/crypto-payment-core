<?php
namespace CryptoPaymentCore\Contracts;

use CryptoPaymentCore\Chain\IncomingTransferCandidate;

/** Re-evaluate exclusive invoice allocation inside the settlement preflight lock. */
interface ExclusiveAddressCorrelator {
    /** @return array{status:string,reason:string,payment_id:?string,invoice_id:?string,transaction_hash:string} */
    public function correlate(IncomingTransferCandidate $candidate): array;
}
