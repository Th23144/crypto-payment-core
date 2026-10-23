<?php
namespace CryptoPaymentCore\Chain;

/**
 * Read-only, bounded chain history query. No invoice/order or settlement intent.
 * Upper/lower bounds and pagination cursor are explicit to avoid hidden scans.
 */
final class IncomingTransferScan {
    public function __construct(
        public readonly string $chainCode,
        public readonly string $tokenCode,
        public readonly string $receiverAddress,
        public readonly int $sinceMilliseconds,
        public readonly int $untilMilliseconds,
        public readonly int $limit = 100,
        public readonly ?string $cursor = null
    ) {
        if ($chainCode === '' || $tokenCode === '' || $receiverAddress === '') {
            throw new \InvalidArgumentException('Incoming transfer scan requires chain, asset and receiver.');
        }
        if ($sinceMilliseconds <= 0 || $untilMilliseconds < $sinceMilliseconds) {
            throw new \InvalidArgumentException('Invalid bounded scan timestamp range.');
        }
        if ($limit < 1 || $limit > 200) {
            throw new \InvalidArgumentException('Scan page size must be 1..200.');
        }
        if ($cursor !== null && ($cursor === '' || strlen($cursor) > 512
            || preg_match('/[\x00-\x20\x7f]/', $cursor))) {
            throw new \InvalidArgumentException('Invalid scan pagination cursor.');
        }
    }
}
