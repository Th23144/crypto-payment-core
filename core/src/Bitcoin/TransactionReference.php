<?php
namespace CryptoPaymentCore\Bitcoin;

final class TransactionReference {
    public static function normalize(string $txid): string {
        $txid = strtolower(trim($txid));
        if (str_starts_with($txid, '0x')) {
            $txid = substr($txid, 2);
        }
        return preg_match('/^[a-f0-9]{64}$/', $txid) ? $txid : '';
    }
}
