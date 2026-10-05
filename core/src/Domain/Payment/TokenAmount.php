<?php
namespace CryptoPaymentCore\Domain\Payment;

use InvalidArgumentException;
use CryptoPaymentCore\Support\DecimalInteger;

final class TokenAmount {
    public function __construct(
        private readonly string $tokenCode,
        private readonly string $rawAmount,
        private readonly int $decimals
    ) {
        if (!preg_match('/^[A-Z0-9._-]{1,32}$/', $tokenCode)) {
            throw new InvalidArgumentException('Invalid token code.');
        }
        if (!preg_match('/^[0-9]+$/', $rawAmount)) {
            throw new InvalidArgumentException('Token raw amount must be an unsigned decimal integer string.');
        }
        if ($decimals < 0 || $decimals > 30) {
            throw new InvalidArgumentException('Token decimals must be between 0 and 30.');
        }
    }

    public static function fromDecimal(string $tokenCode, string $amount, int $decimals): self {
        $amount = trim($amount);
        if (!preg_match('/^([0-9]+)(?:\.([0-9]+))?$/', $amount, $m)) {
            throw new InvalidArgumentException('Invalid decimal token amount.');
        }

        $whole = ltrim($m[1], '0');
        $whole = $whole === '' ? '0' : $whole;
        $fraction = isset($m[2]) ? $m[2] : '';
        $roundDigit = 0;
        if (strlen($fraction) > $decimals) {
            $roundDigit = (int) $fraction[$decimals];
            $fraction = substr($fraction, 0, $decimals);
        }
        $fraction = str_pad($fraction, $decimals, '0');
        $raw = ltrim($whole . $fraction, '0');
        $raw = $raw === '' ? '0' : $raw;
        if ($roundDigit >= 5) {
            $raw = self::increment($raw);
        }

        return new self(strtoupper($tokenCode), $raw, $decimals);
    }

    public function tokenCode(): string { return $this->tokenCode; }
    public function raw(): string { return $this->rawAmount; }
    public function decimals(): int { return $this->decimals; }

    public function decimal(): string {
        if ($this->decimals === 0) {
            return $this->rawAmount;
        }
        $padded = str_pad($this->rawAmount, $this->decimals + 1, '0', STR_PAD_LEFT);
        return substr($padded, 0, -$this->decimals) . '.' . substr($padded, -$this->decimals);
    }

    public function isAtLeast(self $other): bool {
        $this->assertComparable($other);
        return DecimalInteger::compare($this->rawAmount, $other->rawAmount) >= 0;
    }

    private function assertComparable(self $other): void {
        if ($this->tokenCode !== $other->tokenCode || $this->decimals !== $other->decimals) {
            throw new InvalidArgumentException('Token amounts are not comparable.');
        }
    }

    private static function increment(string $value): string {
        $digits = str_split($value);
        $carry = 1;
        for ($i = count($digits) - 1; $i >= 0 && $carry; $i--) {
            $next = ((int) $digits[$i]) + $carry;
            $digits[$i] = (string) ($next % 10);
            $carry = $next >= 10 ? 1 : 0;
        }
        if ($carry) array_unshift($digits, '1');
        return implode('', $digits);
    }
}
