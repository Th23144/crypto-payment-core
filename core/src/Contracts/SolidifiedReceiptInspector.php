<?php
namespace CryptoPaymentCore\Contracts;

use CryptoPaymentCore\Chain\IncomingTransferCandidate;

/** Chain-neutral final-state receipt check; no settlement side effects. */
interface SolidifiedReceiptInspector {
    /** @return array{status:string,reason:string,block_number:?int,block_time:?string} */
    public function inspect(IncomingTransferCandidate $candidate): array;
}
