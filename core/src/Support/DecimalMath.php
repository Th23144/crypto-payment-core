<?php
namespace CryptoPaymentCore\Support;

final class DecimalMath {
    /** @return array{digits:string,scale:int} */
    public static function parse(string $value, int $maxScale = 30): array {
        $value = trim($value);
        if (!preg_match('/^([0-9]+)(?:\.([0-9]+))?$/', $value, $m)) {
            throw new \InvalidArgumentException('Invalid unsigned decimal value.');
        }
        $fraction = $m[2] ?? '';
        if (strlen($fraction) > $maxScale) {
            throw new \InvalidArgumentException('Decimal scale exceeds supported precision.');
        }
        $whole = ltrim($m[1], '0');
        $whole = $whole === '' ? '0' : $whole;
        $digits = ltrim($whole . $fraction, '0');
        return array('digits'=>$digits === '' ? '0' : $digits, 'scale'=>strlen($fraction));
    }

    public static function format(string $digits, int $scale, bool $trimTrailingZeros = true): string {
        $digits = self::normalizeInteger($digits);
        if ($scale < 0) throw new \InvalidArgumentException('Scale cannot be negative.');
        if ($scale === 0) return $digits;
        $padded = str_pad($digits, $scale + 1, '0', STR_PAD_LEFT);
        $out = substr($padded, 0, -$scale) . '.' . substr($padded, -$scale);
        if ($trimTrailingZeros) {
            $out = rtrim(rtrim($out, '0'), '.');
        }
        return $out === '' ? '0' : $out;
    }

    public static function multiply(string $left, string $right): string {
        $left = self::normalizeInteger($left);
        $right = self::normalizeInteger($right);
        if ($left === '0' || $right === '0') return '0';

        $result = '0';
        $zeros = '';
        for ($i = strlen($right) - 1; $i >= 0; $i--) {
            $digit = (int) $right[$i];
            if ($digit !== 0) {
                $part = DecimalInteger::multiplySmall($left, $digit) . $zeros;
                $result = DecimalInteger::add($result, $part);
            }
            $zeros .= '0';
        }
        return self::normalizeInteger($result);
    }

    /** @return array{quotient:string,remainder:string} */
    public static function divide(string $numerator, string $denominator): array {
        $numerator = self::normalizeInteger($numerator);
        $denominator = self::normalizeInteger($denominator);
        if ($denominator === '0') throw new \InvalidArgumentException('Division by zero.');
        if (DecimalInteger::compare($numerator, $denominator) < 0) {
            return array('quotient'=>'0','remainder'=>$numerator);
        }

        $quotient = '';
        $remainder = '0';
        for ($i=0,$n=strlen($numerator);$i<$n;$i++) {
            $remainder = self::normalizeInteger(($remainder === '0' ? '' : $remainder) . $numerator[$i]);
            $qdigit = 0;
            for ($candidate=9;$candidate>=1;$candidate--) {
                $product = DecimalInteger::multiplySmall($denominator, $candidate);
                if (DecimalInteger::compare($product, $remainder) <= 0) {
                    $qdigit = $candidate;
                    $remainder = DecimalInteger::subtract($remainder, $product);
                    break;
                }
            }
            $quotient .= (string) $qdigit;
        }

        return array(
            'quotient'=>self::normalizeInteger($quotient),
            'remainder'=>self::normalizeInteger($remainder),
        );
    }

    public static function ceilDivide(string $numerator, string $denominator): string {
        $result = self::divide($numerator, $denominator);
        return $result['remainder'] === '0'
            ? $result['quotient']
            : DecimalInteger::addSmall($result['quotient'], 1);
    }

    public static function quoteAssetRaw(string $fiatAmount, string $fiatPerAssetRate, int $assetDecimals): string {
        if ($assetDecimals < 0 || $assetDecimals > 30) {
            throw new \InvalidArgumentException('Asset decimals must be between 0 and 30.');
        }
        $fiat = self::parse($fiatAmount, 18);
        $rate = self::parse($fiatPerAssetRate, 18);
        if ($fiat['digits'] === '0') throw new \InvalidArgumentException('Fiat amount must be greater than zero.');
        if ($rate['digits'] === '0') throw new \InvalidArgumentException('Rate must be greater than zero.');

        // fiat/rate * 10^assetDecimals, represented entirely as integers.
        $numerator = $fiat['digits'] . str_repeat('0', $rate['scale'] + $assetDecimals);
        $denominator = $rate['digits'] . str_repeat('0', $fiat['scale']);
        return self::ceilDivide($numerator, $denominator);
    }

    public static function applyBasisPointsCeil(string $rawAmount, int $basisPoints): string {
        if ($basisPoints < 0 || $basisPoints > 10000) {
            throw new \InvalidArgumentException('Basis points must be between 0 and 10000.');
        }
        $rawAmount = self::normalizeInteger($rawAmount);
        if ($basisPoints === 0) return $rawAmount;
        $numerator = self::multiply($rawAmount, (string) (10000 + $basisPoints));
        return self::ceilDivide($numerator, '10000');
    }

    public static function rescaleInteger(string $digits, int $fromScale, int $toScale): string {
        $digits = self::normalizeInteger($digits);
        if ($fromScale < 0 || $toScale < $fromScale) {
            throw new \InvalidArgumentException('Decimal rescaling may only increase scale.');
        }
        return $digits . str_repeat('0', $toScale - $fromScale);
    }

    public static function absoluteDifference(string $left, string $right): string {
        return DecimalInteger::compare($left, $right) >= 0
            ? DecimalInteger::subtract($left, $right)
            : DecimalInteger::subtract($right, $left);
    }

    private static function normalizeInteger(string $value): string {
        if (!preg_match('/^[0-9]+$/', $value)) {
            throw new \InvalidArgumentException('Expected unsigned decimal integer string.');
        }
        $value = ltrim($value, '0');
        return $value === '' ? '0' : $value;
    }
}
