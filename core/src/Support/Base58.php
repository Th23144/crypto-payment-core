<?php
namespace CryptoPaymentCore\Support;

final class Base58 {
    private const ALPHABET = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';

    public static function encode(string $binary): string {
        if ($binary === '') {
            return '';
        }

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

        $leading = 0;
        while ($leading < strlen($binary) && $binary[$leading] === "\x00") {
            $leading++;
        }

        $out = str_repeat('1', $leading);
        $start = count($digits) - 1;
        while ($start > 0 && $digits[$start] === 0) {
            $start--;
        }
        for ($i = $start; $i >= 0; $i--) {
            if ($leading === strlen($binary) && $i === 0 && $digits[$i] === 0) {
                continue;
            }
            $out .= self::ALPHABET[$digits[$i]];
        }
        return $out;
    }

    public static function decode(string $input): string|false {
        $input = trim($input);
        if ($input === '') {
            return false;
        }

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

        $leading = 0;
        while ($leading < strlen($input) && $input[$leading] === '1') {
            $leading++;
        }

        while (count($bytes) > 0 && $bytes[0] === 0) {
            array_shift($bytes);
        }

        $binary = str_repeat("\x00", $leading);
        foreach ($bytes as $byte) {
            $binary .= chr($byte);
        }
        return $binary;
    }
}
