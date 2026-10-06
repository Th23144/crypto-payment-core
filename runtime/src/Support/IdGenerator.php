<?php
namespace CryptoPaymentRuntime\Support;

final class IdGenerator {
    public static function payment(): string { return 'pay_' . bin2hex(random_bytes(12)); }
    public static function invoice(): string { return 'inv_' . bin2hex(random_bytes(12)); }
    public static function quote(): string { return 'quote_' . bin2hex(random_bytes(12)); }
}
