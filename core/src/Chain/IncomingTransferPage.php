<?php
namespace CryptoPaymentCore\Chain;

final class IncomingTransferPage {
    /** @param IncomingTransferCandidate[] $candidates */
    public function __construct(
        public readonly array $candidates,
        public readonly ?string $nextCursor
    ) {}
}
