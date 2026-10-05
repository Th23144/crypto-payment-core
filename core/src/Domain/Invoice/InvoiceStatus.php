<?php
namespace CryptoPaymentCore\Domain\Invoice;

final class InvoiceStatus {
    public const WAITING_PAYMENT = 'waiting_payment';
    public const VERIFICATION_FAILED = 'verification_failed';
    public const MANUAL_REVIEW = 'manual_review';
    public const CANCELLED = 'cancelled';
    public const PAID_CONFIRMED = 'paid_confirmed';

    private function __construct() {}

    public static function reusable(string $status): bool {
        return in_array($status, array(
            self::WAITING_PAYMENT,
            self::VERIFICATION_FAILED,
            self::MANUAL_REVIEW,
            self::PAID_CONFIRMED,
        ), true);
    }
}
