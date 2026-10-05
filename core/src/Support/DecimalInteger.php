<?php
namespace CryptoPaymentCore\Support;

final class DecimalInteger {
    public static function fromHex(string $hex): string {
        $hex = strtolower((string) preg_replace('/[^a-f0-9]/i', '', $hex));
        if ($hex === '') {
            return '';
        }

        $decimal = '0';
        for ($i = 0, $length = strlen($hex); $i < $length; $i++) {
            $decimal = self::multiplySmall($decimal, 16);
            $decimal = self::addSmall($decimal, hexdec($hex[$i]));
        }

        $decimal = ltrim($decimal, '0');
        return $decimal === '' ? '0' : $decimal;
    }

    public static function compare(string $left, string $right): int {
        $left = ltrim((string) preg_replace('/[^0-9]/', '', $left), '0');
        $right = ltrim((string) preg_replace('/[^0-9]/', '', $right), '0');
        $left = $left === '' ? '0' : $left;
        $right = $right === '' ? '0' : $right;

        if (strlen($left) > strlen($right)) {
            return 1;
        }
        if (strlen($left) < strlen($right)) {
            return -1;
        }
        return strcmp($left, $right);
    }

    public static function add(string $left, string $right): string {
        $left = preg_replace('/[^0-9]/', '', $left) ?? '';
        $right = preg_replace('/[^0-9]/', '', $right) ?? '';
        $left = $left === '' ? '0' : $left;
        $right = $right === '' ? '0' : $right;

        $i = strlen($left) - 1;
        $j = strlen($right) - 1;
        $carry = 0;
        $out = '';
        while ($i >= 0 || $j >= 0 || $carry > 0) {
            $sum = ($i >= 0 ? (int) $left[$i--] : 0)
                + ($j >= 0 ? (int) $right[$j--] : 0)
                + $carry;
            $out = (string) ($sum % 10) . $out;
            $carry = intdiv($sum, 10);
        }
        $out = ltrim($out, '0');
        return $out === '' ? '0' : $out;
    }

    public static function subtract(string $left, string $right): string {
        if (self::compare($left, $right) < 0) {
            return '';
        }

        $left = ltrim((string) preg_replace('/[^0-9]/', '', $left), '0');
        $right = ltrim((string) preg_replace('/[^0-9]/', '', $right), '0');
        $left = $left === '' ? '0' : $left;
        $right = $right === '' ? '0' : $right;

        $i = strlen($left) - 1;
        $j = strlen($right) - 1;
        $borrow = 0;
        $out = '';

        while ($i >= 0) {
            $digit = (int) $left[$i] - $borrow - ($j >= 0 ? (int) $right[$j] : 0);
            if ($digit < 0) {
                $digit += 10;
                $borrow = 1;
            } else {
                $borrow = 0;
            }
            $out = (string) $digit . $out;
            $i--;
            $j--;
        }

        $out = ltrim($out, '0');
        return $out === '' ? '0' : $out;
    }

    public static function multiplySmall(string $number, int $multiplier): string {
        $carry = 0;
        $out = '';
        for ($i = strlen($number) - 1; $i >= 0; $i--) {
            $product = ((int) $number[$i]) * $multiplier + $carry;
            $out = (string) ($product % 10) . $out;
            $carry = intdiv($product, 10);
        }
        while ($carry > 0) {
            $out = (string) ($carry % 10) . $out;
            $carry = intdiv($carry, 10);
        }
        $out = ltrim($out, '0');
        return $out === '' ? '0' : $out;
    }

    public static function addSmall(string $number, int $addend): string {
        $carry = $addend;
        $out = '';
        for ($i = strlen($number) - 1; $i >= 0; $i--) {
            $sum = ((int) $number[$i]) + $carry;
            $out = (string) ($sum % 10) . $out;
            $carry = intdiv($sum, 10);
        }
        while ($carry > 0) {
            $out = (string) ($carry % 10) . $out;
            $carry = intdiv($carry, 10);
        }
        $out = ltrim($out, '0');
        return $out === '' ? '0' : $out;
    }
}
