<?php
namespace CryptoPaymentCore\Payment;

use CryptoPaymentCore\Chain\VerificationResult;

final class VerificationPolicy {
    private const RETRYABLE_CODES = array(
        'tron_api_error',
        'tron_api_invalid_response',
        'not_found_or_unconfirmed',
        'tx_not_found_or_unconfirmed',
        'verification_unavailable',
        'chain_provider_error',
        'chain_provider_invalid_response',
        'insufficient_confirmations',
        'provider_network_mismatch',
        'insufficient_finality',
        'chain_reorg_or_inconsistent_view',
        'chain_view_inconsistent',
    );

    private const REJECTED_CODES = array(
        'receiver_mismatch',
        'old_transaction',
        'wrong_token',
        'amount_too_low',
        'no_transfer_event',
        'tx_found_no_transfer_event',
        'tx_found_no_token_logs',
        'transaction_failed',
        'not_matched',
    );

    public static function classify(VerificationResult $result): string {
        if ($result->isOk()) {
            return VerificationDisposition::CONFIRMED;
        }

        $code = strtolower((string) ($result->code() ?? ''));
        if (in_array($code, self::RETRYABLE_CODES, true)) {
            return VerificationDisposition::RETRYABLE;
        }
        if (in_array($code, self::REJECTED_CODES, true)) {
            return VerificationDisposition::REJECTED;
        }

        return VerificationDisposition::MANUAL_REVIEW;
    }
}
