<?php
namespace CryptoPaymentCore\Evm;

final class AddressCodec {
    public static function normalize(string $address): string {
        $address = trim($address);
        if (str_starts_with(strtolower($address), '0x')) {
            $address = substr($address, 2);
        }
        if (!preg_match('/^[a-fA-F0-9]{40}$/', $address)) {
            return '';
        }
        return '0x' . strtolower($address);
    }
}
