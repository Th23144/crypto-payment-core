<?php
namespace CryptoPaymentCore\Bitcoin;

final class BitcoinRpcException extends \RuntimeException {
    public function __construct(
        public readonly int $rpcCode,
        string $message
    ) {
        parent::__construct($message, $rpcCode);
    }
}
