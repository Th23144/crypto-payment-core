<?php
namespace CryptoPaymentCore\Token;

final class UsdtAmount {
    public static function rawToDecimal(string $raw): string {
        $raw = (string) preg_replace('/[^0-9]/', '', $raw);
        if ($raw === '') {
            return '0.000000';
        }
        $raw = ltrim($raw, '0');
        if ($raw === '') {
            $raw = '0';
        }
        if (strlen($raw) <= 6) {
            return '0.' . str_pad($raw, 6, '0', STR_PAD_LEFT);
        }
        return substr($raw, 0, -6) . '.' . substr($raw, -6);
    }
}
