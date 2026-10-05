<?php
namespace CryptoPaymentCore\Evm;

use CryptoPaymentCore\Support\DecimalInteger;

final class EvmQuantity {
    public static function toDecimal(string $hex): string {
        $hex = strtolower(trim($hex));
        if (str_starts_with($hex, '0x')) {
            $hex = substr($hex, 2);
        }
        if ($hex === '' || !preg_match('/^[a-f0-9]+$/', $hex)) {
            return '';
        }
        return DecimalInteger::fromHex($hex);
    }

    public static function toInt(string $hex): int {
        $decimal = self::toDecimal($hex);
        if ($decimal === '' || strlen($decimal) > 18) {
            return 0;
        }
        return (int) $decimal;
    }
}
