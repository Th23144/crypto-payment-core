<?php
namespace CryptoPaymentCore\Solana;

use CryptoPaymentCore\Support\Base58;

final class TransactionReference {
    public static function normalize(string $signature): string {
        $signature = trim($signature);
        $decoded = Base58::decode($signature);
        if ($decoded === false || strlen($decoded) !== 64) {
            return '';
        }
        return $signature;
    }
}
