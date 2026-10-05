<?php
namespace CryptoPaymentCore\Evm;

final class TransactionReference {
    public static function normalize(string $reference): string {
        $reference = trim($reference);
        if (str_starts_with(strtolower($reference), '0x')) {
            $reference = substr($reference, 2);
        }
        if (!preg_match('/^[a-fA-F0-9]{64}$/', $reference)) {
            return '';
        }
        return '0x' . strtolower($reference);
    }
}
