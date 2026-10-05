<?php
/**
 * Shared Project 2 transaction-verification and settlement service.
 *
 * TronGrid HTTP remains outside the order advisory lock. The service reserves
 * a rate-limit attempt under the lock, performs provider verification without
 * the lock, then re-enters the same order lock family to persist deterministic
 * failure state or complete idempotent settlement.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('SF_Crypto_Pay_Payment_Service')) {
    final class SF_Crypto_Pay_Payment_Service {
        const RATE_SHORT_WINDOW = 60;
        const RATE_SHORT_LIMIT = 5;
        const RATE_LONG_WINDOW = 900;
        const RATE_LONG_LIMIT = 20;

        /**
         * No public hooks are required; REST/admin-post controllers call the service.
         *
         * @return bool
         */
        public static function bootstrap() {
            return true;
        }

        /**
         * Verify a submitted TRON transaction hash and settle the order if valid.
         *
         * @param WC_Order $order WooCommerce order.
         * @param object   $invoice Invoice row.
         * @param string   $tx_hash Submitted hash.
         * @return array|WP_Error Structured service result.
         */
        public static function verify_and_settle($order, $invoice, $tx_hash) {
            $base = self::validate_order_invoice_pair($order, $invoice);
            if (is_wp_error($base)) {
                return $base;
            }

            $tx_hash = strtolower(trim((string) $tx_hash));
            if (!preg_match('/^[a-f0-9]{64}$/', $tx_hash)) {
                // Locked requirement: malformed input does not mutate Invoice
                // status and does not create a customer order note.
                return array(
                    'ok' => false,
                    'code' => 'invalid_format',
                    'message' => 'Enter a valid TRON transaction hash.',
                    'retryable' => true,
                    'http_status' => 400,
                    'invoice' => $invoice,
                    'order' => $order,
                );
            }

            // Fast idempotency path: a repeated submission after this plugin has
            // already completed the order must not consume rate-limit quota or
            // call TronGrid again. A paid order without this plugin's settlement
            // reference is not silently claimed as a crypto success.
            if ($order->is_paid()) {
                $stored_tx = strtolower((string) $order->get_meta('_sf_crypto_tx_hash', true));
                if ('paid_confirmed' === (string) $invoice->status
                    && $stored_tx
                    && hash_equals($stored_tx, $tx_hash)) {
                    return self::already_confirmed_result($order, $invoice);
                }
                return new WP_Error('sf_crypto_order_already_paid', 'This order is already paid.');
            }

            // A rare interrupted settlement may have persisted paid_confirmed on
            // the invoice before WooCommerce reached a paid order state. M5 lets
            // the common application layer reconcile the exact transaction first;
            // WooCommerce payment_complete() remains an adapter responsibility.
            if ('paid_confirmed' === (string) $invoice->status) {
                $invoice_tx = strtolower((string) $invoice->tx_hash);
                if (!$invoice_tx || !hash_equals($invoice_tx, $tx_hash)) {
                    return new WP_Error('manual_review', 'This payment requires store review.');
                }

                if (class_exists('SF_Crypto_Pay_Core_Application') && SF_Crypto_Pay_Core_Application::available()) {
                    $core_result = SF_Crypto_Pay_Core_Application::submit_transaction($order, $invoice, $tx_hash);
                    if (is_wp_error($core_result)) {
                        return self::persist_manual_review(
                            $order,
                            $invoice,
                            $tx_hash,
                            $core_result->get_error_code(),
                            'Crypto Payment Core could not safely reconcile an interrupted settlement.'
                        );
                    }
                    return self::adapt_core_application_result($order, $invoice, $tx_hash, $core_result);
                }

                return self::settle_verified_payment(
                    $order,
                    $invoice,
                    $tx_hash,
                    array(
                        'ok' => true,
                        'amount_raw' => (string) $invoice->paid_amount_raw,
                        'from_address' => '',
                        'to_address' => (string) $invoice->receiver_address,
                        'block_number' => null,
                        'block_timestamp' => null,
                        'raw_response' => array('recovery' => true),
                    ),
                    'yes' === (string) $order->get_meta('_sf_crypto_sandbox_test', true)
                );
            }

            $configuration = self::validate_invoice_network_configuration($invoice);
            if (is_wp_error($configuration)) {
                return self::persist_manual_review(
                    $order,
                    $invoice,
                    $tx_hash,
                    $configuration->get_error_code(),
                    'Invoice network configuration changed after the payment invoice was created.'
                );
            }

            $rate = self::reserve_verification_attempt((int) $order->get_id());
            if (is_wp_error($rate)) {
                return $rate;
            }

            // M5 authoritative path: the common PaymentApplicationService now
            // owns duplicate-transaction enforcement, provider verification and
            // invoice state transitions. WooCommerce only adapts the resulting
            // payment state into order lifecycle/notes. The V0.3.0 path remains
            // below as an explicit compatibility fallback.
            if (class_exists('SF_Crypto_Pay_Core_Application') && SF_Crypto_Pay_Core_Application::available()) {
                $core_result = SF_Crypto_Pay_Core_Application::submit_transaction($order, $invoice, $tx_hash);
                if (is_wp_error($core_result)) {
                    return self::persist_manual_review(
                        $order,
                        $invoice,
                        $tx_hash,
                        $core_result->get_error_code(),
                        'Crypto Payment Core could not complete the payment operation safely.'
                    );
                }
                return self::adapt_core_application_result($order, $invoice, $tx_hash, $core_result);
            }

            $duplicate = function_exists('sf_crypto_pay_duplicate_context')
                ? sf_crypto_pay_duplicate_context($tx_hash, (int) $order->get_id())
                : array('found' => false);
            if (!empty($duplicate['found'])) {
                return self::persist_deterministic_failure(
                    $order,
                    $invoice,
                    $tx_hash,
                    'duplicate_tx',
                    'This transaction has already been used for another order.',
                    409
                );
            }

            // SECURITY / CONCURRENCY BOUNDARY: no advisory lock is held while
            // TronGrid performs network I/O.
            $verification = class_exists('SF_Crypto_Pay_Core_Bridge')
                ? SF_Crypto_Pay_Core_Bridge::verify_tron_usdt_payment(
                    $tx_hash,
                    (string) $invoice->receiver_address,
                    (string) $invoice->expected_amount_raw,
                    (string) $invoice->created_at
                )
                : (function_exists('sf_crypto_pay_verify_tron_usdt_payment')
                    ? sf_crypto_pay_verify_tron_usdt_payment(
                        $tx_hash,
                        (string) $invoice->receiver_address,
                        (string) $invoice->expected_amount_raw,
                        (string) $invoice->created_at
                    )
                    : array('ok' => false, 'code' => 'verification_unavailable', 'message' => 'Verification service is unavailable.'));

            if (empty($verification['ok'])) {
                return self::handle_verification_failure($order, $invoice, $tx_hash, $verification);
            }

            return self::settle_verified_payment($order, $invoice, $tx_hash, $verification, false);
        }


        /**
         * Translate a platform-neutral PaymentOperationResult into the existing
         * WooCommerce response/order contract. Core owns verification and payment
         * state; this adapter owns WooCommerce payment_complete(), notices/notes,
         * and compatibility metadata that is not part of the domain model.
         *
         * @param WC_Order $order WooCommerce order.
         * @param object $invoice Legacy invoice row.
         * @param string $tx_hash Submitted transaction hash.
         * @param object $core_result PaymentOperationResult.
         * @return array|WP_Error
         */
        private static function adapt_core_application_result($order, $invoice, $tx_hash, $core_result) {
            $code = isset($core_result->code) ? sanitize_key((string) $core_result->code) : 'core_application_failed';
            $ok = !empty($core_result->ok);
            $retryable = !empty($core_result->retryable);
            $verification = isset($core_result->verification) && is_array($core_result->verification)
                ? $core_result->verification
                : array();

            if ($ok && in_array($code, array('payment_confirmed', 'payment_already_confirmed'), true)) {
                return self::finalize_core_confirmed_payment($order, $invoice, $tx_hash, $verification, $code);
            }

            $core_payment = isset($core_result->payment) ? $core_result->payment : null;
            $core_status = $core_payment && method_exists($core_payment, 'status') ? (string) $core_payment->status() : '';
            if ('verification_failed' === $core_status || 'duplicate_tx' === $code) {
                return self::decorate_core_deterministic_failure($order, $invoice, $tx_hash, $code);
            }

            if ('manual_review' === $core_status || 'manual_review' === $code) {
                return self::decorate_core_manual_review($order, $invoice, $tx_hash, $code);
            }

            if ($retryable) {
                if (function_exists('sf_crypto_pay_log')) {
                    sf_crypto_pay_log(
                        (string) $invoice->invoice_id,
                        (int) $order->get_id(),
                        'core_verification_retryable_' . $code,
                        'Crypto Payment Core returned a retryable verification result; invoice state was not advanced.'
                    );
                }
                return array(
                    'ok' => false,
                    'code' => $code,
                    'message' => self::customer_message($code),
                    'retryable' => true,
                    'http_status' => in_array($code, array('not_found_or_unconfirmed', 'tx_not_found_or_unconfirmed'), true) ? 202 : 503,
                    'invoice' => SF_Crypto_Pay_Invoice_Service::get_invoice((string) $invoice->invoice_id, (int) $order->get_id()),
                    'order' => wc_get_order((int) $order->get_id()),
                );
            }

            return self::decorate_core_manual_review($order, $invoice, $tx_hash, $code);
        }

        /**
         * Complete the WooCommerce side after Core has atomically confirmed the
         * invoice and claimed the transaction reference.
         *
         * @return array|WP_Error
         */
        private static function finalize_core_confirmed_payment($order, $invoice, $tx_hash, $verification, $core_code) {
            if (!class_exists('SF_Crypto_Pay_Order_Lock')) {
                return new WP_Error('sf_crypto_lock_unavailable', 'Payment write lock is unavailable.');
            }

            $order_id = (int) $order->get_id();
            $invoice_id = (string) $invoice->invoice_id;
            return SF_Crypto_Pay_Order_Lock::with_lock($order_id, function () use ($order_id, $invoice_id, $tx_hash, $verification, $core_code) {
                $fresh_order = wc_get_order($order_id);
                $fresh_invoice = SF_Crypto_Pay_Invoice_Service::get_invoice($invoice_id, $order_id);
                if (!$fresh_order || !$fresh_invoice) {
                    return new WP_Error('sf_crypto_state_reload_failed', 'Payment state could not be reloaded.');
                }

                $tx_hash = strtolower((string) $tx_hash);
                $invoice_tx = strtolower((string) $fresh_invoice->tx_hash);
                if ('paid_confirmed' !== (string) $fresh_invoice->status || !$invoice_tx || !hash_equals($invoice_tx, $tx_hash)) {
                    return self::mark_settlement_manual_review_without_nested_lock(
                        $fresh_order,
                        $fresh_invoice,
                        'core_projection_mismatch',
                        'Crypto Payment Core confirmed the transaction but the Woo invoice projection did not match.'
                    );
                }

                if ($fresh_order->is_paid()) {
                    $stored_tx = strtolower((string) $fresh_order->get_meta('_sf_crypto_tx_hash', true));
                    if ($stored_tx && hash_equals($stored_tx, $tx_hash)) {
                        return self::already_confirmed_result($fresh_order, $fresh_invoice);
                    }
                    return new WP_Error('sf_crypto_order_already_paid', 'This order is already paid.');
                }

                if (in_array((string) $fresh_order->get_status(), array('cancelled', 'refunded', 'completed', 'trash'), true)) {
                    return new WP_Error('sf_crypto_order_terminal', 'This order can no longer accept payment.');
                }

                if (class_exists('SF_Crypto_Pay_Core_Application')) {
                    $ledger = SF_Crypto_Pay_Core_Application::ensure_confirmed_transaction($fresh_order, $fresh_invoice, $tx_hash);
                    if (is_wp_error($ledger)) {
                        return self::mark_settlement_manual_review_without_nested_lock(
                            $fresh_order,
                            $fresh_invoice,
                            $ledger->get_error_code(),
                            'Core-confirmed transaction could not be reconciled into the WooCommerce transaction ledger.'
                        );
                    }
                }

                $amount_raw = isset($fresh_invoice->paid_amount_raw) && '' !== (string) $fresh_invoice->paid_amount_raw
                    ? (string) $fresh_invoice->paid_amount_raw
                    : (isset($verification['amount_raw']) ? preg_replace('/[^0-9]/', '', (string) $verification['amount_raw']) : (string) $fresh_invoice->expected_amount_raw);
                $amount_decimal = isset($fresh_invoice->paid_amount_decimal) && '' !== (string) $fresh_invoice->paid_amount_decimal
                    ? (string) $fresh_invoice->paid_amount_decimal
                    : (function_exists('sf_crypto_pay_raw_usdt_to_decimal') ? sf_crypto_pay_raw_usdt_to_decimal($amount_raw) : (string) $fresh_invoice->expected_amount_decimal);

                $fresh_order->update_meta_data('_sf_crypto_tx_hash', $tx_hash);
                $fresh_order->update_meta_data('_sf_crypto_paid_amount', $amount_decimal);
                $fresh_order->update_meta_data('_sf_crypto_sandbox_test', 'no');
                $fresh_order->save();

                if (!$fresh_order->is_paid()) {
                    $fresh_order->payment_complete($tx_hash);
                }

                $fresh_order = wc_get_order($order_id);
                if (!$fresh_order || !$fresh_order->is_paid()) {
                    return self::mark_settlement_manual_review_without_nested_lock(
                        $fresh_order ?: $order,
                        $fresh_invoice,
                        'woocommerce_payment_complete_failed',
                        'WooCommerce did not reach a paid state after Core-confirmed settlement.'
                    );
                }

                $verification['amount_raw'] = $amount_raw;
                $verification['amount_decimal'] = $amount_decimal;
                return self::reconcile_paid_order_without_nested_lock(
                    $fresh_order,
                    $fresh_invoice,
                    $tx_hash,
                    $verification,
                    false
                );
            });
        }

        /** @return array|WP_Error */
        private static function decorate_core_deterministic_failure($order, $invoice, $tx_hash, $code) {
            if (!class_exists('SF_Crypto_Pay_Order_Lock')) {
                return new WP_Error('sf_crypto_lock_unavailable', 'Payment write lock is unavailable.');
            }
            $order_id = (int) $order->get_id();
            $invoice_id = (string) $invoice->invoice_id;
            $message = self::customer_message($code);

            return SF_Crypto_Pay_Order_Lock::with_lock($order_id, function () use ($order_id, $invoice_id, $tx_hash, $code, $message) {
                $fresh_order = wc_get_order($order_id);
                $fresh_invoice = SF_Crypto_Pay_Invoice_Service::get_invoice($invoice_id, $order_id);
                if (!$fresh_order || !$fresh_invoice) {
                    return new WP_Error('sf_crypto_state_reload_failed', 'Payment state could not be reloaded.');
                }
                if ($fresh_order->is_paid()) {
                    return new WP_Error('sf_crypto_order_already_paid', 'This order is already paid.');
                }

                $fresh_order->update_meta_data('_sf_crypto_status', 'verification_failed');
                $fresh_order->update_meta_data('_sf_crypto_last_rejected_tx_hash', strtolower((string) $tx_hash));
                $fresh_order->update_meta_data('_sf_crypto_reject_code', strtoupper(sanitize_key($code)));
                $fresh_order->update_meta_data('_sf_crypto_reject_reason', $message);

                $fingerprint = hash('sha256', strtolower((string) $tx_hash) . '|' . sanitize_key($code));
                $previous = (string) $fresh_order->get_meta('_sf_crypto_last_reject_note_fingerprint', true);
                if (!$previous || !hash_equals($previous, $fingerprint)) {
                    $fresh_order->add_order_note('Crypto transaction hash rejected [' . strtoupper(sanitize_key($code)) . ']. ' . $message . ' Submitted TX: ' . strtolower((string) $tx_hash));
                    $fresh_order->update_meta_data('_sf_crypto_last_reject_note_fingerprint', $fingerprint);
                }
                $fresh_order->save();

                return array(
                    'ok' => false,
                    'code' => sanitize_key($code),
                    'message' => $message,
                    'retryable' => true,
                    'http_status' => 'duplicate_tx' === sanitize_key($code) ? 409 : 422,
                    'invoice' => SF_Crypto_Pay_Invoice_Service::get_invoice($invoice_id, $order_id),
                    'order' => wc_get_order($order_id),
                );
            });
        }

        /** @return array|WP_Error */
        private static function decorate_core_manual_review($order, $invoice, $tx_hash, $code) {
            if (!class_exists('SF_Crypto_Pay_Order_Lock')) {
                return new WP_Error('sf_crypto_lock_unavailable', 'Payment write lock is unavailable.');
            }
            $order_id = (int) $order->get_id();
            $invoice_id = (string) $invoice->invoice_id;
            return SF_Crypto_Pay_Order_Lock::with_lock($order_id, function () use ($order_id, $invoice_id, $tx_hash, $code) {
                $fresh_order = wc_get_order($order_id);
                $fresh_invoice = SF_Crypto_Pay_Invoice_Service::get_invoice($invoice_id, $order_id);
                if (!$fresh_order || !$fresh_invoice) {
                    return new WP_Error('sf_crypto_state_reload_failed', 'Payment state could not be reloaded.');
                }
                if ($fresh_order->is_paid() && 'paid_confirmed' === (string) $fresh_invoice->status) {
                    return self::already_confirmed_result($fresh_order, $fresh_invoice);
                }

                $fresh_order->update_meta_data('_sf_crypto_status', 'manual_review');
                $fresh_order->update_meta_data('_sf_crypto_last_rejected_tx_hash', strtolower((string) $tx_hash));
                $fresh_order->update_meta_data('_sf_crypto_reject_code', strtoupper(sanitize_key($code)));
                $fresh_order->update_meta_data('_sf_crypto_reject_reason', 'Payment verification requires store review.');
                if ('yes' !== (string) $fresh_order->get_meta('_sf_crypto_manual_review_note_written', true)) {
                    $fresh_order->add_order_note('Crypto payment requires manual review. Crypto Payment Core code: ' . sanitize_key($code) . '.');
                    $fresh_order->update_meta_data('_sf_crypto_manual_review_note_written', 'yes');
                }
                $fresh_order->save();

                return array(
                    'ok' => false,
                    'code' => 'manual_review',
                    'message' => 'Payment verification requires store review. Please do not submit another transaction.',
                    'retryable' => false,
                    'http_status' => 409,
                    'invoice' => SF_Crypto_Pay_Invoice_Service::get_invoice($invoice_id, $order_id),
                    'order' => wc_get_order($order_id),
                );
            });
        }

        /**
         * Execute the administrator-only Sandbox success path through the same
         * idempotent settlement lock used by verified real payments.
         *
         * Permission checks remain the responsibility of the caller.
         *
         * @param WC_Order $order WooCommerce order.
         * @param object   $invoice Invoice row.
         * @return array|WP_Error
         */
        public static function sandbox_success($order, $invoice) {
            $base = self::validate_order_invoice_pair($order, $invoice, true);
            if (is_wp_error($base)) {
                return $base;
            }

            if ($order->is_paid()) {
                $stored_tx = (string) $order->get_meta('_sf_crypto_tx_hash', true);
                if ('paid_confirmed' === (string) $invoice->status
                    && 'yes' === (string) $order->get_meta('_sf_crypto_sandbox_test', true)
                    && $stored_tx) {
                    return self::already_confirmed_result($order, $invoice);
                }
                return new WP_Error('sf_crypto_order_already_paid', 'This order is already paid.');
            }

            $sandbox_tx_hash = 'sandbox_' . substr(
                preg_replace('/[^a-zA-Z0-9_\-]/', '', (string) $invoice->invoice_id),
                0,
                70
            ) . '_' . time();

            $verification = array(
                'ok' => true,
                'amount_raw' => (string) $invoice->expected_amount_raw,
                'from_address' => '',
                'to_address' => (string) $invoice->receiver_address,
                'block_number' => null,
                'block_timestamp' => null,
                'raw_response' => array('sandbox' => true),
            );

            return self::settle_verified_payment($order, $invoice, $sandbox_tx_hash, $verification, true);
        }

        /**
         * Map provider verification failure into retryable, deterministic, or
         * manual-review behavior.
         *
         * @param WC_Order $order WooCommerce order.
         * @param object   $invoice Invoice row.
         * @param string   $tx_hash Submitted hash.
         * @param array    $verification Provider result.
         * @return array|WP_Error
         */
        private static function handle_verification_failure($order, $invoice, $tx_hash, $verification) {
            $code = !empty($verification['code']) ? sanitize_key($verification['code']) : 'verify_failed';

            $disposition = class_exists('SF_Crypto_Pay_Core_Bridge')
                ? SF_Crypto_Pay_Core_Bridge::verification_disposition($verification)
                : 'manual_review';

            if ('retryable' === $disposition) {
                if (function_exists('sf_crypto_pay_log')) {
                    sf_crypto_pay_log(
                        (string) $invoice->invoice_id,
                        (int) $order->get_id(),
                        'verification_retryable_' . $code,
                        'Transaction verification did not reach a deterministic result; Invoice state was left unchanged.'
                    );
                }
                return array(
                    'ok' => false,
                    'code' => $code,
                    'message' => self::customer_message($code),
                    'retryable' => true,
                    'http_status' => in_array($code, array('not_found_or_unconfirmed', 'tx_not_found_or_unconfirmed'), true) ? 202 : 503,
                    'invoice' => self::reload_invoice($invoice),
                    'order' => self::reload_order($order),
                );
            }

            if ('rejected' === $disposition) {
                return self::persist_deterministic_failure(
                    $order,
                    $invoice,
                    $tx_hash,
                    $code,
                    self::customer_message($code),
                    422
                );
            }

            // Configuration/parsing anomalies are not customer-fixable and are
            // held for administrator review rather than destructively labelled
            // as a normal verification failure.
            return self::persist_manual_review(
                $order,
                $invoice,
                $tx_hash,
                $code,
                self::customer_message($code)
            );
        }

        /**
         * Reserve a real transaction-verification attempt under the shared
         * order lock using persistent plugin logs as the rate-limit ledger.
         *
         * @param int $order_id WooCommerce order ID.
         * @return true|WP_Error
         */
        private static function reserve_verification_attempt($order_id) {
            if (!class_exists('SF_Crypto_Pay_Order_Lock')) {
                return new WP_Error('sf_crypto_lock_unavailable', 'Payment write lock is unavailable.');
            }

            return SF_Crypto_Pay_Order_Lock::with_lock($order_id, function () use ($order_id) {
                global $wpdb;
                $table = $wpdb->prefix . 'sf_crypto_logs';
                $now = current_time('timestamp');
                $short_since = date('Y-m-d H:i:s', $now - self::RATE_SHORT_WINDOW);
                $long_since = date('Y-m-d H:i:s', $now - self::RATE_LONG_WINDOW);

                $short_count = (int) $wpdb->get_var(
                    $wpdb->prepare(
                        "SELECT COUNT(*) FROM {$table} WHERE order_id = %d AND event_type = %s AND created_at >= %s",
                        $order_id,
                        'tx_verify_attempt',
                        $short_since
                    )
                );
                $long_count = (int) $wpdb->get_var(
                    $wpdb->prepare(
                        "SELECT COUNT(*) FROM {$table} WHERE order_id = %d AND event_type = %s AND created_at >= %s",
                        $order_id,
                        'tx_verify_attempt',
                        $long_since
                    )
                );

                if ($short_count >= self::RATE_SHORT_LIMIT || $long_count >= self::RATE_LONG_LIMIT) {
                    return new WP_Error(
                        'rate_limited',
                        'Too many verification attempts. Please wait before trying again.',
                        array('retryable' => true, 'http_status' => 429)
                    );
                }

                $inserted = $wpdb->insert($table, array(
                    'invoice_id' => null,
                    'order_id' => $order_id,
                    'event_type' => 'tx_verify_attempt',
                    'message' => 'Transaction verification attempt reserved by rate limiter.',
                    'created_at' => current_time('mysql'),
                ));

                if (false === $inserted) {
                    return new WP_Error('rate_limit_write_failed', 'Verification service is temporarily unavailable.', array('retryable' => true, 'http_status' => 503));
                }

                return true;
            }, 5);
        }

        /**
         * Persist a deterministic customer-correctable verification failure.
         *
         * @param WC_Order $order WooCommerce order.
         * @param object   $invoice Invoice row.
         * @param string   $tx_hash Submitted hash.
         * @param string   $code Failure code.
         * @param string   $message Customer-safe message.
         * @param int      $http_status HTTP status for REST.
         * @return array|WP_Error
         */
        private static function persist_deterministic_failure($order, $invoice, $tx_hash, $code, $message, $http_status) {
            if (!class_exists('SF_Crypto_Pay_Order_Lock')) {
                return new WP_Error('sf_crypto_lock_unavailable', 'Payment write lock is unavailable.');
            }

            $order_id = (int) $order->get_id();
            $invoice_id = (string) $invoice->invoice_id;
            return SF_Crypto_Pay_Order_Lock::with_lock($order_id, function () use ($order_id, $invoice_id, $tx_hash, $code, $message, $http_status) {
                $fresh_order = function_exists('wc_get_order') ? wc_get_order($order_id) : false;
                $fresh_invoice = class_exists('SF_Crypto_Pay_Invoice_Service')
                    ? SF_Crypto_Pay_Invoice_Service::get_invoice($invoice_id, $order_id)
                    : null;

                if (!$fresh_order || !$fresh_invoice) {
                    return new WP_Error('sf_crypto_state_reload_failed', 'Payment state could not be reloaded.');
                }

                if ($fresh_order->is_paid() && 'paid_confirmed' === (string) $fresh_invoice->status) {
                    return self::already_confirmed_result($fresh_order, $fresh_invoice);
                }
                if ($fresh_order->is_paid()) {
                    return new WP_Error('sf_crypto_order_already_paid', 'This order is already paid.');
                }
                if ('paid_confirmed' === (string) $fresh_invoice->status) {
                    return new WP_Error('manual_review', 'This payment requires store review.');
                }

                if (in_array((string) $fresh_order->get_status(), array('cancelled', 'refunded', 'completed', 'trash'), true)) {
                    return new WP_Error('sf_crypto_order_terminal', 'This order can no longer accept payment.');
                }

                if (class_exists('SF_Crypto_Pay_Invoice_Service')) {
                    SF_Crypto_Pay_Invoice_Service::update_status($invoice_id, 'verification_failed');
                }

                $fresh_order->update_meta_data('_sf_crypto_status', 'verification_failed');
                $fresh_order->update_meta_data('_sf_crypto_last_rejected_tx_hash', $tx_hash);
                $fresh_order->update_meta_data('_sf_crypto_reject_code', strtoupper(sanitize_key($code)));
                $fresh_order->update_meta_data('_sf_crypto_reject_reason', $message);

                $fingerprint = hash('sha256', strtolower($tx_hash) . '|' . sanitize_key($code));
                $previous_fingerprint = (string) $fresh_order->get_meta('_sf_crypto_last_reject_note_fingerprint', true);
                if (!hash_equals($previous_fingerprint, $fingerprint)) {
                    $fresh_order->add_order_note(
                        'Crypto transaction hash rejected [' . strtoupper(sanitize_key($code)) . ']. ' . $message . ' Submitted TX: ' . strtolower($tx_hash)
                    );
                    $fresh_order->update_meta_data('_sf_crypto_last_reject_note_fingerprint', $fingerprint);
                }
                $fresh_order->save();

                if (function_exists('sf_crypto_pay_log')) {
                    sf_crypto_pay_log($invoice_id, $order_id, 'tx_rejected_' . sanitize_key($code), $message);
                }

                return array(
                    'ok' => false,
                    'code' => sanitize_key($code),
                    'message' => $message,
                    'retryable' => true,
                    'http_status' => $http_status,
                    'invoice' => SF_Crypto_Pay_Invoice_Service::get_invoice($invoice_id, $order_id),
                    'order' => wc_get_order($order_id),
                );
            });
        }

        /**
         * Persist a fail-closed manual-review state for non-customer-fixable
         * verification/settlement anomalies.
         *
         * @return array|WP_Error
         */
        private static function persist_manual_review($order, $invoice, $tx_hash, $code, $message) {
            if (!class_exists('SF_Crypto_Pay_Order_Lock')) {
                return new WP_Error('sf_crypto_lock_unavailable', 'Payment write lock is unavailable.');
            }

            $order_id = (int) $order->get_id();
            $invoice_id = (string) $invoice->invoice_id;
            return SF_Crypto_Pay_Order_Lock::with_lock($order_id, function () use ($order_id, $invoice_id, $tx_hash, $code, $message) {
                $fresh_order = wc_get_order($order_id);
                $fresh_invoice = SF_Crypto_Pay_Invoice_Service::get_invoice($invoice_id, $order_id);
                if (!$fresh_order || !$fresh_invoice) {
                    return new WP_Error('sf_crypto_state_reload_failed', 'Payment state could not be reloaded.');
                }

                if ($fresh_order->is_paid() && 'paid_confirmed' === (string) $fresh_invoice->status) {
                    return self::already_confirmed_result($fresh_order, $fresh_invoice);
                }
                if ($fresh_order->is_paid()) {
                    return new WP_Error('sf_crypto_order_already_paid', 'This order is already paid.');
                }
                if ('paid_confirmed' === (string) $fresh_invoice->status) {
                    return new WP_Error('manual_review', 'This payment requires store review.');
                }

                SF_Crypto_Pay_Invoice_Service::update_status($invoice_id, 'manual_review');
                $fresh_order->update_meta_data('_sf_crypto_status', 'manual_review');
                $fresh_order->update_meta_data('_sf_crypto_last_rejected_tx_hash', strtolower($tx_hash));
                $fresh_order->update_meta_data('_sf_crypto_reject_code', strtoupper(sanitize_key($code)));
                $fresh_order->update_meta_data('_sf_crypto_reject_reason', $message);

                if ('yes' !== (string) $fresh_order->get_meta('_sf_crypto_manual_review_note_written', true)) {
                    $fresh_order->add_order_note('Crypto payment requires manual review. ' . $message);
                    $fresh_order->update_meta_data('_sf_crypto_manual_review_note_written', 'yes');
                }
                $fresh_order->save();

                if (function_exists('sf_crypto_pay_log')) {
                    sf_crypto_pay_log($invoice_id, $order_id, 'manual_review_' . sanitize_key($code), $message);
                }

                return array(
                    'ok' => false,
                    'code' => 'manual_review',
                    'message' => 'Payment verification requires store review. Please do not submit another transaction.',
                    'retryable' => false,
                    'http_status' => 409,
                    'invoice' => SF_Crypto_Pay_Invoice_Service::get_invoice($invoice_id, $order_id),
                    'order' => wc_get_order($order_id),
                );
            });
        }

        /**
         * Complete a verified or Sandbox payment at most once under the order lock.
         *
         * @param WC_Order $order WooCommerce order.
         * @param object   $invoice Invoice row.
         * @param string   $tx_hash Transaction/sandbox reference.
         * @param array    $verification Verification payload.
         * @param bool     $sandbox Whether this is the manager Sandbox path.
         * @return array|WP_Error
         */
        private static function settle_verified_payment($order, $invoice, $tx_hash, $verification, $sandbox) {
            if (!class_exists('SF_Crypto_Pay_Order_Lock')) {
                return new WP_Error('sf_crypto_lock_unavailable', 'Payment write lock is unavailable.');
            }

            $order_id = (int) $order->get_id();
            $invoice_id = (string) $invoice->invoice_id;
            return SF_Crypto_Pay_Order_Lock::with_lock($order_id, function () use ($order_id, $invoice_id, $tx_hash, $verification, $sandbox) {
                global $wpdb;

                $fresh_order = wc_get_order($order_id);
                $fresh_invoice = SF_Crypto_Pay_Invoice_Service::get_invoice($invoice_id, $order_id);
                if (!$fresh_order || !$fresh_invoice) {
                    return new WP_Error('sf_crypto_state_reload_failed', 'Payment state could not be reloaded.');
                }

                $tx_hash = strtolower((string) $tx_hash);
                $stored_tx = strtolower((string) $fresh_order->get_meta('_sf_crypto_tx_hash', true));
                $invoice_tx = isset($fresh_invoice->tx_hash) ? strtolower((string) $fresh_invoice->tx_hash) : '';

                // If WooCommerce is already paid, only this plugin's own stored
                // settlement reference may be reconciled as an idempotent crypto
                // success. A payment completed by some other path is never claimed.
                if ($fresh_order->is_paid()) {
                    if ($stored_tx
                        && ('paid_confirmed' === (string) $fresh_invoice->status || $invoice_tx)
                        && (hash_equals($stored_tx, $tx_hash) || ($invoice_tx && hash_equals($stored_tx, $invoice_tx)))) {
                        return self::reconcile_paid_order_without_nested_lock(
                            $fresh_order,
                            $fresh_invoice,
                            $stored_tx,
                            $verification,
                            $sandbox
                        );
                    }

                    return new WP_Error('sf_crypto_order_already_paid', 'This order is already paid.');
                }

                if (in_array((string) $fresh_order->get_status(), array('cancelled', 'refunded', 'completed', 'trash'), true)) {
                    return new WP_Error('sf_crypto_order_terminal', 'This order can no longer accept payment.');
                }

                if ('manual_review' === (string) $fresh_invoice->status && !$sandbox) {
                    return new WP_Error('manual_review', 'This payment requires store review.');
                }

                // Recover a rare interrupted write only for the exact transaction
                // already captured by the invoice. This prevents paid_confirmed
                // alone from becoming a browser-trusted success state.
                if ('paid_confirmed' === (string) $fresh_invoice->status) {
                    if (!$invoice_tx || !hash_equals($invoice_tx, $tx_hash)) {
                        return self::mark_settlement_manual_review_without_nested_lock(
                            $fresh_order,
                            $fresh_invoice,
                            'partial_settlement_reference_mismatch',
                            'Invoice was marked paid but WooCommerce was not paid and the transaction reference did not match.'
                        );
                    }
                }

                if (!$sandbox) {
                    $duplicate = function_exists('sf_crypto_pay_duplicate_context')
                        ? sf_crypto_pay_duplicate_context($tx_hash, $order_id)
                        : array('found' => false);
                    if (!empty($duplicate['found'])) {
                        return self::persist_duplicate_without_nested_lock($fresh_order, $fresh_invoice, $tx_hash);
                    }

                    $tx_table = $wpdb->prefix . 'sf_crypto_transactions';
                    $existing_tx_row = $wpdb->get_row(
                        $wpdb->prepare(
                            "SELECT * FROM {$tx_table} WHERE chain_code = %s AND tx_hash = %s LIMIT 1",
                            (string) $fresh_invoice->chain_code,
                            $tx_hash
                        )
                    );
                    if ($existing_tx_row) {
                        if ((int) $existing_tx_row->order_id !== $order_id) {
                            return self::persist_duplicate_without_nested_lock($fresh_order, $fresh_invoice, $tx_hash);
                        }
                    } else {
                        $amount_raw = isset($verification['amount_raw']) ? preg_replace('/[^0-9]/', '', (string) $verification['amount_raw']) : '0';
                        $amount_decimal = function_exists('sf_crypto_pay_raw_usdt_to_decimal')
                            ? sf_crypto_pay_raw_usdt_to_decimal($amount_raw)
                            : '0';

                        $inserted = $wpdb->insert($tx_table, array(
                            'invoice_id' => $invoice_id,
                            'order_id' => $order_id,
                            'chain_code' => (string) $fresh_invoice->chain_code,
                            'token_code' => 'USDT',
                            'tx_hash' => $tx_hash,
                            'from_address' => isset($verification['from_address']) ? (string) $verification['from_address'] : '',
                            'to_address' => isset($verification['to_address']) ? (string) $verification['to_address'] : '',
                            'amount_decimal' => $amount_decimal,
                            'amount_raw' => $amount_raw,
                            'block_number' => isset($verification['block_number']) ? absint($verification['block_number']) : null,
                            'block_timestamp' => isset($verification['block_timestamp']) ? $verification['block_timestamp'] : null,
                            'confirmations' => null,
                            'status' => 'verified',
                            'raw_response' => isset($verification['raw_response']) ? wp_json_encode($verification['raw_response']) : '',
                            'created_at' => current_time('mysql'),
                            'updated_at' => current_time('mysql'),
                        ));

                        if (false === $inserted) {
                            $race_row = $wpdb->get_row(
                                $wpdb->prepare(
                                    "SELECT * FROM {$tx_table} WHERE chain_code = %s AND tx_hash = %s LIMIT 1",
                                    (string) $fresh_invoice->chain_code,
                                    $tx_hash
                                )
                            );
                            if ($race_row && (int) $race_row->order_id !== $order_id) {
                                return self::persist_duplicate_without_nested_lock($fresh_order, $fresh_invoice, $tx_hash);
                            }
                            if (!$race_row) {
                                return self::mark_settlement_manual_review_without_nested_lock(
                                    $fresh_order,
                                    $fresh_invoice,
                                    'transaction_record_failed',
                                    'Verified transaction could not be recorded safely.'
                                );
                            }
                        }
                    }
                }

                $amount_raw = $sandbox
                    ? (string) $fresh_invoice->expected_amount_raw
                    : (isset($verification['amount_raw']) ? preg_replace('/[^0-9]/', '', (string) $verification['amount_raw']) : '0');
                $amount_decimal = function_exists('sf_crypto_pay_raw_usdt_to_decimal')
                    ? sf_crypto_pay_raw_usdt_to_decimal($amount_raw)
                    : (string) $fresh_invoice->expected_amount_decimal;

                // Persist the verified reference before invoking WooCommerce so
                // an interrupted request can be reconciled on an exact retry.
                $fresh_order->update_meta_data('_sf_crypto_tx_hash', $tx_hash);
                $fresh_order->update_meta_data('_sf_crypto_paid_amount', $amount_decimal);
                $fresh_order->update_meta_data('_sf_crypto_sandbox_test', $sandbox ? 'yes' : 'no');
                $fresh_order->save();

                // All plugin settlement entry points share this lock. The only
                // payment_complete() call site is guarded by authoritative paid
                // state immediately before invocation.
                if (!$fresh_order->is_paid()) {
                    $fresh_order->payment_complete($tx_hash);
                }

                $fresh_order = wc_get_order($order_id);
                if (!$fresh_order || !$fresh_order->is_paid()) {
                    return self::mark_settlement_manual_review_without_nested_lock(
                        $fresh_order ?: $order,
                        $fresh_invoice,
                        'woocommerce_payment_complete_failed',
                        'WooCommerce did not reach a paid state after verified settlement.'
                    );
                }

                return self::reconcile_paid_order_without_nested_lock(
                    $fresh_order,
                    $fresh_invoice,
                    $tx_hash,
                    array_merge($verification, array(
                        'amount_raw' => $amount_raw,
                        'amount_decimal' => $amount_decimal,
                    )),
                    $sandbox
                );
            });
        }

        /**
         * Reconcile the custom invoice/notes to an already-paid WooCommerce
         * order while the shared order lock is held. This repairs a request that
         * was interrupted after payment_complete() without ever calling it again.
         *
         * @return array|WP_Error
         */
        private static function reconcile_paid_order_without_nested_lock($order, $invoice, $tx_hash, $verification, $sandbox) {
            if (!$order || !$order->is_paid()) {
                return new WP_Error('sf_crypto_order_not_paid', 'WooCommerce payment is not complete.');
            }

            $amount_raw = isset($verification['amount_raw'])
                ? preg_replace('/[^0-9]/', '', (string) $verification['amount_raw'])
                : (string) $invoice->paid_amount_raw;
            if ('' === $amount_raw) {
                $amount_raw = (string) $invoice->expected_amount_raw;
            }
            $amount_decimal = isset($verification['amount_decimal']) && '' !== (string) $verification['amount_decimal']
                ? (string) $verification['amount_decimal']
                : (function_exists('sf_crypto_pay_raw_usdt_to_decimal')
                    ? sf_crypto_pay_raw_usdt_to_decimal($amount_raw)
                    : (string) $invoice->expected_amount_decimal);

            $updated = SF_Crypto_Pay_Invoice_Service::update_status((string) $invoice->invoice_id, 'paid_confirmed', array(
                'tx_hash' => (string) $tx_hash,
                'paid_amount_decimal' => $amount_decimal,
                'paid_amount_raw' => $amount_raw,
                'paid_at' => !empty($invoice->paid_at) ? $invoice->paid_at : current_time('mysql'),
                'confirmed_at' => current_time('mysql'),
            ));

            $order->update_meta_data('_sf_crypto_tx_hash', (string) $tx_hash);
            $order->update_meta_data('_sf_crypto_status', 'paid_confirmed');
            $order->update_meta_data('_sf_crypto_paid_amount', $amount_decimal);
            $order->update_meta_data('_sf_crypto_sandbox_test', $sandbox ? 'yes' : 'no');
            $order->delete_meta_data('_sf_crypto_reject_reason');
            $order->delete_meta_data('_sf_crypto_reject_code');
            $order->delete_meta_data('_sf_crypto_last_rejected_tx_hash');

            $note_key = '_sf_crypto_success_note_reference';
            $written_reference = (string) $order->get_meta($note_key, true);
            if (!hash_equals($written_reference, (string) $tx_hash)) {
                if ($sandbox) {
                    $order->add_order_note(
                        'SANDBOX TEST MODE: Crypto payment success was simulated by an administrator. No blockchain payment was made. Amount: ' . $amount_decimal . ' USDT. Simulated TX: ' . $tx_hash
                    );
                } else {
                    $order->add_order_note(
                        'USDT payment automatically verified. Amount: ' . $amount_decimal . ' USDT. TX: ' . $tx_hash
                    );
                }
                $order->update_meta_data($note_key, (string) $tx_hash);
            }
            $order->save();

            if (!$updated) {
                if (function_exists('sf_crypto_pay_log')) {
                    sf_crypto_pay_log(
                        (string) $invoice->invoice_id,
                        (int) $order->get_id(),
                        'invoice_reconciliation_pending',
                        'WooCommerce is paid, but the crypto invoice paid_confirmed write could not be persisted.'
                    );
                }
            } elseif (!hash_equals($written_reference, (string) $tx_hash) && function_exists('sf_crypto_pay_log')) {
                sf_crypto_pay_log(
                    (string) $invoice->invoice_id,
                    (int) $order->get_id(),
                    $sandbox ? 'sandbox_payment_success' : 'tx_verified',
                    $sandbox ? 'Sandbox crypto payment success simulated.' : 'USDT-TRC20 payment automatically verified.'
                );
            }

            return array(
                'ok' => true,
                'code' => $updated ? 'payment_confirmed' : 'payment_confirmed_invoice_reconciliation_pending',
                'message' => 'Payment confirmed.',
                'retryable' => false,
                'http_status' => 200,
                'sandbox' => (bool) $sandbox,
                'invoice' => SF_Crypto_Pay_Invoice_Service::get_invoice((string) $invoice->invoice_id, (int) $order->get_id()),
                'order' => wc_get_order((int) $order->get_id()),
            );
        }

        /**
         * Persist duplicate state while an order lock is already held.
         *
         * @return array
         */
        private static function persist_duplicate_without_nested_lock($order, $invoice, $tx_hash) {
            $message = 'This transaction has already been used for another order.';
            SF_Crypto_Pay_Invoice_Service::update_status($invoice->invoice_id, 'verification_failed');
            $order->update_meta_data('_sf_crypto_status', 'verification_failed');
            $order->update_meta_data('_sf_crypto_last_rejected_tx_hash', strtolower((string) $tx_hash));
            $order->update_meta_data('_sf_crypto_reject_code', 'DUPLICATE_TX');
            $order->update_meta_data('_sf_crypto_reject_reason', $message);
            $order->save();

            return array(
                'ok' => false,
                'code' => 'duplicate_tx',
                'message' => $message,
                'retryable' => true,
                'http_status' => 409,
                'invoice' => SF_Crypto_Pay_Invoice_Service::get_invoice($invoice->invoice_id, $order->get_id()),
                'order' => wc_get_order($order->get_id()),
            );
        }

        /**
         * Fail closed into manual review while the settlement lock is held.
         *
         * @return array
         */
        private static function mark_settlement_manual_review_without_nested_lock($order, $invoice, $code, $internal_message) {
            SF_Crypto_Pay_Invoice_Service::update_status($invoice->invoice_id, 'manual_review');
            $order->update_meta_data('_sf_crypto_status', 'manual_review');
            $order->update_meta_data('_sf_crypto_reject_code', strtoupper(sanitize_key($code)));
            $order->update_meta_data('_sf_crypto_reject_reason', 'Payment verification requires store review.');
            if ('yes' !== (string) $order->get_meta('_sf_crypto_manual_review_note_written', true)) {
                $order->add_order_note('Crypto payment requires manual review. ' . $internal_message);
                $order->update_meta_data('_sf_crypto_manual_review_note_written', 'yes');
            }
            $order->save();
            if (function_exists('sf_crypto_pay_log')) {
                sf_crypto_pay_log($invoice->invoice_id, $order->get_id(), 'manual_review_' . sanitize_key($code), $internal_message);
            }

            return array(
                'ok' => false,
                'code' => 'manual_review',
                'message' => 'Payment verification requires store review. Please do not submit another transaction.',
                'retryable' => false,
                'http_status' => 409,
                'invoice' => SF_Crypto_Pay_Invoice_Service::get_invoice($invoice->invoice_id, $order->get_id()),
                'order' => wc_get_order($order->get_id()),
            );
        }

        /**
         * Idempotent success representation.
         *
         * @return array
         */
        private static function already_confirmed_result($order, $invoice) {
            if (!$order || !$order->is_paid()) {
                return new WP_Error('manual_review', 'This payment requires store review.');
            }

            return array(
                'ok' => true,
                'code' => 'payment_already_confirmed',
                'message' => 'Payment has already been confirmed.',
                'retryable' => false,
                'http_status' => 200,
                'sandbox' => 'yes' === (string) $order->get_meta('_sf_crypto_sandbox_test', true),
                'invoice' => $invoice,
                'order' => $order,
            );
        }

        /**
         * Ensure the administrator's currently selected TRON environment still
         * matches the immutable environment captured by this invoice. The core
         * V0.2.8 TronGrid verifier intentionally remains unchanged and reads the
         * current gateway settings, so a configuration change must fail closed
         * before any provider request is sent for an older invoice.
         *
         * @param object $invoice Invoice row.
         * @return true|WP_Error
         */
        private static function validate_invoice_network_configuration($invoice) {
            $settings = get_option('woocommerce_spatial_flow_crypto_settings', array());
            $mode = function_exists('sf_crypto_pay_get_tron_network_mode')
                ? sf_crypto_pay_get_tron_network_mode($settings)
                : 'mainnet';
            $current_chain = function_exists('sf_crypto_pay_get_tron_chain_code')
                ? sf_crypto_pay_get_tron_chain_code($mode)
                : 'TRON';

            if ('USDT' !== strtoupper((string) $invoice->token_code)
                || (string) $invoice->chain_code !== (string) $current_chain) {
                return new WP_Error(
                    'invoice_network_configuration_changed',
                    'Invoice network configuration no longer matches the active gateway configuration.'
                );
            }

            return true;
        }

        /**
         * Validate that an Invoice belongs to the supplied Crypto order.
         *
         * @param WC_Order $order Order.
         * @param object   $invoice Invoice row.
         * @param bool     $allow_manager_override Allow manual_review for Sandbox.
         * @return true|WP_Error
         */
        private static function validate_order_invoice_pair($order, $invoice, $allow_manager_override = false) {
            if (!class_exists('WC_Order') || !($order instanceof WC_Order)) {
                return new WP_Error('sf_crypto_invalid_order', 'Invalid WooCommerce order.');
            }
            if (!class_exists('SF_Crypto_Pay_Order_Guard') || !SF_Crypto_Pay_Order_Guard::is_crypto_order($order)) {
                return new WP_Error('sf_crypto_wrong_gateway', 'Order does not use the Spatial Flow Crypto gateway.');
            }
            if (!$invoice || empty($invoice->invoice_id) || (int) $invoice->order_id !== (int) $order->get_id()) {
                return new WP_Error('invoice_mismatch', 'Crypto invoice does not belong to this order.');
            }
            if ('cancelled' === (string) $invoice->status) {
                return new WP_Error('invoice_cancelled', 'This crypto invoice is cancelled.');
            }
            if ('manual_review' === (string) $invoice->status && !$allow_manager_override) {
                return new WP_Error('manual_review', 'This payment requires store review.');
            }
            return true;
        }

        private static function reload_order($order) {
            return function_exists('wc_get_order') ? wc_get_order((int) $order->get_id()) : $order;
        }

        private static function reload_invoice($invoice) {
            return class_exists('SF_Crypto_Pay_Invoice_Service')
                ? SF_Crypto_Pay_Invoice_Service::get_invoice((string) $invoice->invoice_id, (int) $invoice->order_id)
                : $invoice;
        }

        /**
         * Customer-safe error mapping. Raw TronGrid/provider detail is never
         * returned through REST responses.
         *
         * @param string $code Internal verifier code.
         * @return string
         */
        public static function customer_message($code) {
            $messages = array(
                'invalid_format' => 'Enter a valid TRON transaction hash.',
                'receiver_mismatch' => 'This transaction was not sent to the payment address for this order.',
                'old_transaction' => 'This transaction occurred before this payment invoice was created and cannot be reused.',
                'wrong_token' => 'This transaction is not a valid USDT payment on the configured TRON network.',
                'amount_too_low' => 'The received amount is below the amount required for this order.',
                'no_transfer_event' => 'No qualifying USDT token transfer was found in this transaction.',
                'tx_found_no_transfer_event' => 'No qualifying USDT token transfer was found in this transaction.',
                'tx_found_no_token_logs' => 'No qualifying USDT token transfer was found in this transaction.',
                'transaction_failed' => 'This blockchain transaction did not complete successfully.',
                'not_matched' => 'This transaction could not be matched to this payment invoice.',
                'duplicate_tx' => 'This transaction has already been used for another order.',
                'tron_api_error' => 'Payment verification is temporarily unavailable. Please try again shortly.',
                'tron_api_invalid_response' => 'Payment verification is temporarily unavailable. Please try again shortly.',
                'not_found_or_unconfirmed' => 'This transaction has not been confirmed yet. Check the hash or try again shortly.',
                'tx_not_found_or_unconfirmed' => 'This transaction has not been confirmed yet. Check the hash or try again shortly.',
                'config_receiver_invalid' => 'Payment verification requires store review.',
                'config_token_contract_missing' => 'Payment verification requires store review.',
                'amount_parse_failed' => 'Payment verification requires store review.',
            );

            $code = sanitize_key((string) $code);
            return isset($messages[$code]) ? $messages[$code] : 'Payment verification requires store review.';
        }
    }
}
