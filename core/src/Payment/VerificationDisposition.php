<?php
namespace CryptoPaymentCore\Payment;

final class VerificationDisposition {
    public const CONFIRMED = 'confirmed';
    public const RETRYABLE = 'retryable';
    public const REJECTED = 'rejected';
    public const MANUAL_REVIEW = 'manual_review';

    private function __construct() {}
}
