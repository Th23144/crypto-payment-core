<?php
namespace CryptoPaymentCore\Tron;

final class AddressCodec {
    private const ALPHABET = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';

    public static function normalizeToHex(string $address): string {
        $address = trim($address);
        if ($address === '') {
            return '';
        }
        if (str_starts_with(strtolower($address), '0x')) {
            $address = substr($address, 2);
        }
        if (preg_match('/^41[a-fA-F0-9]{40}$/', $address)) {
            return strtolower($address);
        }
        if (preg_match('/^[a-fA-F0-9]{40}$/', $address)) {
            return strtolower('41' . $address);
        }
        if (isset($address[0]) && $address[0] === 'T') {
            $bytes = self::base58CheckDecode($address);
            if ($bytes === false || strlen($bytes) !== 21 || ord($bytes[0]) !== 0x41) {
                return '';
            }
            return strtolower(bin2hex($bytes));
        }
        return '';
    }

    public static function formatForDisplay(string $address): string {
        $hex = self::normalizeToHex($address);
        if ($hex !== '') {
            $base58 = self::hexToBase58Check($hex);
            if ($base58 !== '') {
                return $base58;
            }
        }
        return trim($address);
    }

    public static function hexToBase58Check(string $hex): string {
        $hex = strtolower(trim($hex));
        if (str_starts_with($hex, '0x')) {
            $hex = substr($hex, 2);
        }
        if (preg_match('/^[a-f0-9]{40}$/', $hex)) {
            $hex = '41' . $hex;
        }
        if (!preg_match('/^41[a-f0-9]{40}$/', $hex)) {
            return '';
        }
        $payload = hex2bin($hex);
        return $payload === false ? '' : self::base58CheckEncode($payload);
    }

    public static function base58CheckEncode(string $payload): string {
        $checksum = substr(hash('sha256', hash('sha256', $payload, true), true), 0, 4);
        $binary = $payload . $checksum;
        $digits = array(0);

        for ($i = 0, $length = strlen($binary); $i < $length; $i++) {
            $carry = ord($binary[$i]);
            for ($j = 0, $count = count($digits); $j < $count; $j++) {
                $carry += $digits[$j] << 8;
                $digits[$j] = $carry % 58;
                $carry = intdiv($carry, 58);
            }
            while ($carry > 0) {
                $digits[] = $carry % 58;
                $carry = intdiv($carry, 58);
            }
        }

        $result = '';
        for ($i = 0, $length = strlen($binary); $i < $length && $binary[$i] === "\x00"; $i++) {
            $result .= self::ALPHABET[0];
        }
        for ($i = count($digits) - 1; $i >= 0; $i--) {
            $result .= self::ALPHABET[$digits[$i]];
        }
        return $result;
    }

    public static function base58CheckDecode(string $input): string|false {
        $indexes = array();
        for ($i = 0, $length = strlen(self::ALPHABET); $i < $length; $i++) {
            $indexes[self::ALPHABET[$i]] = $i;
        }

        $bytes = array(0);
        for ($i = 0, $length = strlen($input); $i < $length; $i++) {
            $char = $input[$i];
            if (!isset($indexes[$char])) {
                return false;
            }
            $carry = $indexes[$char];
            for ($j = count($bytes) - 1; $j >= 0; $j--) {
                $carry += $bytes[$j] * 58;
                $bytes[$j] = $carry & 0xff;
                $carry >>= 8;
            }
            while ($carry > 0) {
                array_unshift($bytes, $carry & 0xff);
                $carry >>= 8;
            }
        }

        for ($i = 0, $length = strlen($input); $i < $length && $input[$i] === '1'; $i++) {
            array_unshift($bytes, 0);
        }

        $binary = '';
        foreach ($bytes as $byte) {
            $binary .= chr($byte);
        }
        if (strlen($binary) < 5) {
            return false;
        }

        $payload = substr($binary, 0, -4);
        $checksum = substr($binary, -4);
        $hash = hash('sha256', hash('sha256', $payload, true), true);
        if (substr($hash, 0, 4) !== $checksum) {
            return false;
        }
        return $payload;
    }
}
