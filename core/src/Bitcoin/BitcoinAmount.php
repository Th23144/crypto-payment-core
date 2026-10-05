<?php
namespace CryptoPaymentCore\Bitcoin;

final class BitcoinAmount {
    public static function toSatoshis(mixed $value): string {
        if (is_float($value)) {
            $decimal = number_format($value, 8, '.', '');
        } elseif (is_int($value)) {
            $decimal = (string) $value;
        } elseif (is_string($value)) {
            $decimal = trim($value);
        } else {
            return '';
        }

        if (!preg_match('/^([0-9]+)(?:\.([0-9]{1,8}))?$/', $decimal, $m)) {
            return '';
        }
        $whole = ltrim($m[1], '0');
        $whole = $whole === '' ? '0' : $whole;
        $fraction = isset($m[2]) ? str_pad($m[2], 8, '0') : '00000000';
        $raw = ltrim($whole . $fraction, '0');
        return $raw === '' ? '0' : $raw;
    }
}
