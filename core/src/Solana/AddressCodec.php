<?php
namespace CryptoPaymentCore\Solana;

use CryptoPaymentCore\Support\Base58;

final class AddressCodec {
    public static function normalize(string $address): string {
        $address = trim($address);
        $decoded = Base58::decode($address);
        if ($decoded === false || strlen($decoded) !== 32) {
            return '';
        }
        return $address;
    }
}
