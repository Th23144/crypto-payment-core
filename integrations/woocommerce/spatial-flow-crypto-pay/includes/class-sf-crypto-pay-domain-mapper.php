<?php
/**
 * Compatibility mapper between V0.3.0 WooCommerce persistence and the
 * platform-neutral Payment domain. This file deliberately uses PHP 7.4 syntax
 * while keeping WordPress/WooCommerce persistence details out of Core.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('SF_Crypto_Pay_Domain_Mapper')) {
    final class SF_Crypto_Pay_Domain_Mapper {
        /**
         * Hydrate a Core Payment aggregate from the existing Woo order + invoice
         * row without changing either persistence contract.
         *
         * @param object $order WC_Order-like object.
         * @param object $invoice Legacy invoice row.
         * @return object|WP_Error CryptoPaymentCore\Domain\Payment\Payment.
         */
        public static function to_core_payment($order, $invoice) {
            if (!class_exists('SF_Crypto_Pay_Core_Bridge') || !SF_Crypto_Pay_Core_Bridge::core_available()) {
                return new WP_Error('sf_crypto_core_unavailable', 'Crypto Payment Core is unavailable.');
            }
            if (!$order || !is_object($order) || !method_exists($order, 'get_id') || !$invoice || !is_object($invoice)) {
                return new WP_Error('sf_crypto_domain_mapping_invalid', 'Payment mapping requires an order and invoice.');
            }

            try {
                $order_id = (int) $order->get_id();
                $invoice_id = isset($invoice->invoice_id) ? (string) $invoice->invoice_id : '';
                $chain = isset($invoice->chain_code) ? strtoupper((string) $invoice->chain_code) : 'TRON';
                $token = isset($invoice->token_code) ? strtoupper((string) $invoice->token_code) : 'USDT';
                $expected_raw = isset($invoice->expected_amount_raw) ? preg_replace('/[^0-9]/', '', (string) $invoice->expected_amount_raw) : '';
                if ('' === $expected_raw) {
                    return new WP_Error('sf_crypto_domain_mapping_amount', 'Invoice expected amount is invalid.');
                }

                $decimals = 'USDT' === $token ? 6 : 6;
                $expected = new \CryptoPaymentCore\Domain\Payment\TokenAmount($token, $expected_raw, $decimals);
                $paid = null;
                $paid_raw = isset($invoice->paid_amount_raw) ? preg_replace('/[^0-9]/', '', (string) $invoice->paid_amount_raw) : '';
                if ('' !== $paid_raw && '0' !== ltrim($paid_raw, '0')) {
                    $paid = new \CryptoPaymentCore\Domain\Payment\TokenAmount($token, $paid_raw, $decimals);
                }

                $tx_hash = isset($invoice->tx_hash) ? strtolower(trim((string) $invoice->tx_hash)) : '';
                if ('' === $tx_hash && method_exists($order, 'get_meta')) {
                    $tx_hash = strtolower(trim((string) $order->get_meta('_sf_crypto_tx_hash', true)));
                }

                $failure_code = null;
                if (method_exists($order, 'get_meta')) {
                    $failure_code = trim((string) $order->get_meta('_sf_crypto_reject_code', true));
                    if ('' === $failure_code) {
                        $failure_code = null;
                    }
                }

                $legacy_status = isset($invoice->status) ? (string) $invoice->status : 'waiting_payment';
                // V0.3.0 could persist the transient `tx_submitted` status before
                // verification completed. Core deliberately has no equivalent
                // transient state because submit() performs verification in the
                // same application operation. Treat it as waiting_payment when
                // hydrating so an old interrupted row can be retried and can
                // still transition deterministically to verification_failed.
                $core_status = 'tx_submitted' === $legacy_status ? 'waiting_payment' : $legacy_status;

                // The legacy Woo invoice stores a real UTC deadline. Do not
                // silently lose it when hydrating the Core aggregate: the
                // application must use the confirmed chain block timestamp,
                // not the time a delayed provider response is received.
                if (isset($invoice->expires_at) && trim((string) $invoice->expires_at) !== ''
                    && self::parse_optional_invoice_expiry((string) $invoice->expires_at) === null) {
                    return new WP_Error('sf_crypto_invoice_expiry_invalid', 'Invoice expiry could not be safely parsed.');
                }
                $core_invoice = new \CryptoPaymentCore\Domain\Invoice\Invoice(
                    $invoice_id,
                    $chain,
                    $expected,
                    isset($invoice->receiver_address) ? (string) $invoice->receiver_address : '',
                    isset($invoice->fiat_currency) ? (string) $invoice->fiat_currency : 'USD',
                    isset($invoice->fiat_amount) ? (string) $invoice->fiat_amount : (isset($invoice->expected_amount_decimal) ? (string) $invoice->expected_amount_decimal : '0'),
                    self::parse_legacy_date(isset($invoice->created_at) ? (string) $invoice->created_at : ''),
                    $core_status,
                    '' !== $tx_hash ? $tx_hash : null,
                    $paid,
                    self::parse_optional_legacy_date(isset($invoice->paid_at) ? (string) $invoice->paid_at : ''),
                    self::parse_optional_legacy_date(isset($invoice->confirmed_at) ? (string) $invoice->confirmed_at : ''),
                    $failure_code,
                    null, // No Core asset registry/fingerprint in legacy Woo storage.
                    false,
                    self::parse_optional_invoice_expiry(isset($invoice->expires_at) ? (string) $invoice->expires_at : '')
                );

                $blog_id = function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 1;
                return new \CryptoPaymentCore\Domain\Payment\Payment(
                    'woo:' . $blog_id . ':' . $order_id,
                    'woocommerce:' . $blog_id . ':' . $order_id,
                    $core_invoice
                );
            } catch (\Throwable $e) {
                return new WP_Error('sf_crypto_domain_mapping_failed', 'Payment state could not be mapped into Crypto Payment Core.');
            }
        }

        /**
         * Produce a write projection for the existing invoice table and order
         * metadata. M5 can apply this projection without changing legacy keys.
         *
         * @param object $payment CryptoPaymentCore\Domain\Payment\Payment.
         * @return array|WP_Error
         */
        public static function legacy_projection($payment) {
            if (!$payment instanceof \CryptoPaymentCore\Domain\Payment\Payment) {
                return new WP_Error('sf_crypto_domain_projection_invalid', 'Invalid Core payment aggregate.');
            }

            $invoice = $payment->invoice();
            $paid = $invoice->paidAmount();
            $tx_hash = (string) ($invoice->transactionHash() ?: '');

            return array(
                'invoice' => array(
                    'status' => $invoice->status(),
                    'tx_hash' => $tx_hash,
                    'paid_amount_raw' => $paid ? $paid->raw() : '0',
                    'paid_amount_decimal' => $paid ? $paid->decimal() : '0',
                    'paid_at' => self::format_legacy_date($invoice->paidAt()),
                    'confirmed_at' => self::format_legacy_date($invoice->confirmedAt()),
                    'failure_code' => $invoice->failureCode(),
                ),
                'order_meta' => array(
                    '_sf_crypto_invoice_id' => $invoice->id(),
                    '_sf_crypto_chain' => $invoice->chainCode(),
                    '_sf_crypto_token' => $invoice->tokenCode(),
                    '_sf_crypto_expected_amount' => $invoice->expectedAmount()->decimal(),
                    '_sf_crypto_receiver_address' => $invoice->receiverAddress(),
                    '_sf_crypto_status' => $invoice->status(),
                    '_sf_crypto_tx_hash' => $tx_hash,
                    '_sf_crypto_paid_amount' => $paid ? $paid->decimal() : '0',
                    '_sf_crypto_reject_code' => $invoice->failureCode() ? strtoupper((string) $invoice->failureCode()) : '',
                ),
            );
        }

        private static function parse_legacy_date($value) {
            $value = trim((string) $value);
            if ('' === $value) {
                return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            }
            if (function_exists('get_gmt_from_date')) {
                $gmt = get_gmt_from_date($value);
                if ($gmt) {
                    $value = (string) $gmt;
                }
            }
            return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        }

        private static function parse_optional_legacy_date($value) {
            $value = trim((string) $value);
            return '' === $value ? null : self::parse_legacy_date($value);
        }

        private static function parse_optional_invoice_expiry($value) {
            $value = trim((string) $value);
            if ('' === $value) {
                return null;
            }
            // Strict parsing applies ONLY to the payment deadline. Keep the
            // existing tolerant paid_at/confirmed_at migration semantics intact.
            $tz = new \DateTimeZone('UTC');
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, $tz);
            return $parsed instanceof \DateTimeImmutable
                && $parsed->format('Y-m-d H:i:s') === $value
                ? $parsed
                : null;
        }

        private static function format_legacy_date($value) {
            if (!$value instanceof \DateTimeImmutable) {
                return null;
            }
            $gmt = $value->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            return function_exists('get_date_from_gmt') ? get_date_from_gmt($gmt) : $gmt;
        }
    }
}
