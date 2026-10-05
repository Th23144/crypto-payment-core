<?php
namespace CryptoPaymentCore\Domain\Invoice;

final class InvoiceStatus {
    public const WAITING_PAYMENT = 'waiting_payment';
    public const PARTIALLY_PAID = 'partially_paid';
    public const VERIFICATION_FAILED = 'verification_failed';
    public const EXPIRED = 'expired';
    public const LATE_PAYMENT = 'late_payment';
    public const MANUAL_REVIEW = 'manual_review';
    public const CANCELLED = 'cancelled';
    public const PAID_CONFIRMED = 'paid_confirmed';
    public const PAID_OVERPAID = 'paid_overpaid';

    private function __construct() {}

    public static function reusable(string $status): bool {
        return in_array($status, array(
            self::WAITING_PAYMENT,
            self::PARTIALLY_PAID,
            self::VERIFICATION_FAILED,
            self::MANUAL_REVIEW,
            self::PAID_CONFIRMED,
            self::PAID_OVERPAID,
        ), true);
    }

    public static function paid(string $status): bool {
        return in_array($status, array(self::PAID_CONFIRMED, self::PAID_OVERPAID), true);
    }
}
