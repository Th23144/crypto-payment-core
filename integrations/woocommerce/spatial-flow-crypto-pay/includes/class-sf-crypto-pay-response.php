<?php
/**
 * Unified customer-safe Project 2 REST response serializer.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('SF_Crypto_Pay_Response')) {
    final class SF_Crypto_Pay_Response {
        public static function bootstrap() {
            return true;
        }

        /**
         * Build the locked first-phase response envelope.
         *
         * @param bool   $success Success flag.
         * @param string $code Stable response code.
         * @param string $message Customer-safe English message.
         * @param bool   $retryable Whether retry is allowed/useful.
         * @param mixed  $order WC_Order or null.
         * @param mixed  $invoice Invoice row or null.
         * @param array  $extra Additional safe fields.
         * @return array
         */
        public static function payload($success, $code, $message, $retryable, $order = null, $invoice = null, $extra = array()) {
            $payment = array(
                'verification_mode' => 'manual_tx_hash',
                'auto_detection' => false,
                'confirmed' => self::is_confirmed($order, $invoice),
                'paid_amount_decimal' => $invoice && isset($invoice->paid_amount_decimal) && (string) $invoice->paid_amount_decimal !== '0.00000000'
                    ? (string) $invoice->paid_amount_decimal
                    : null,
                'tx_hash' => $invoice && !empty($invoice->tx_hash) ? (string) $invoice->tx_hash : null,
                'sandbox' => $order && 'yes' === (string) $order->get_meta('_sf_crypto_sandbox_test', true),
            );

            $payload = array(
                'success' => (bool) $success,
                'code' => sanitize_key((string) $code),
                'message' => (string) $message,
                'retryable' => (bool) $retryable,
                'order' => self::order($order),
                'invoice' => self::invoice($invoice, $order),
                'payment' => $payment,
                'actions' => self::actions($order, $invoice),
                // Intentionally null: canonical WooCommerce order-received URLs
                // contain the raw Order Key. The browser should reload the
                // already-authorized order-pay URL after confirmed=true, where
                // the Step-2B server redirect sends it to the canonical result.
                'redirect_url' => null,
            );

            if (is_array($extra)) {
                foreach ($extra as $key => $value) {
                    if (in_array($key, array('order', 'invoice', 'payment', 'actions', 'redirect_url'), true)
                        && is_array($value)
                        && isset($payload[$key])
                        && is_array($payload[$key])) {
                        $payload[$key] = array_merge($payload[$key], $value);
                    } elseif (!in_array($key, array('workspace_token', 'order_key', 'raw_response', 'api_key'), true)) {
                        $payload[$key] = $value;
                    }
                }
            }

            return $payload;
        }

        /**
         * Convert a payload into a WordPress REST response.
         *
         * @param array $payload Response payload.
         * @param int   $status HTTP status.
         * @return WP_REST_Response
         */
        public static function rest($payload, $status = 200) {
            $response = new WP_REST_Response($payload, (int) $status);
            $response->header('Cache-Control', 'no-store, private');
            $response->header('Referrer-Policy', 'no-referrer');
            return $response;
        }

        /**
         * Build a customer-safe error payload from WP_Error.
         *
         * @param WP_Error $error Error.
         * @param mixed    $order Order.
         * @param mixed    $invoice Invoice.
         * @return array
         */
        public static function from_wp_error($error, $order = null, $invoice = null) {
            $code = is_wp_error($error) ? sanitize_key($error->get_error_code()) : 'request_failed';
            $data = is_wp_error($error) ? $error->get_error_data() : array();
            $retryable = is_array($data) && !empty($data['retryable']);

            return self::payload(
                false,
                $code ?: 'request_failed',
                self::safe_error_message($code),
                $retryable,
                $order,
                $invoice
            );
        }

        /**
         * Order serialization intentionally excludes customer PII and Order Key.
         */
        public static function order($order) {
            if (!class_exists('WC_Order') || !($order instanceof WC_Order)) {
                return null;
            }

            return array(
                'id' => (int) $order->get_id(),
                'number' => (string) $order->get_order_number(),
                'status' => (string) $order->get_status(),
                'payment_method' => (string) $order->get_payment_method(),
                'fiat_currency' => (string) $order->get_currency(),
                'fiat_amount' => (string) $order->get_total(),
                'is_paid' => (bool) $order->is_paid(),
            );
        }

        /**
         * Invoice serialization for Project 2. Operational expiry remains off.
         */
        public static function invoice($invoice, $order = null) {
            if (!$invoice || !is_object($invoice)) {
                return null;
            }

            $environment = 'mainnet';
            $chain_code = isset($invoice->chain_code) ? (string) $invoice->chain_code : 'TRON';
            if ('TRON_NILE' === $chain_code) {
                $environment = 'nile';
            } elseif ('TRON_SHASTA' === $chain_code) {
                $environment = 'shasta';
            }

            $network_label = function_exists('sf_crypto_pay_get_tron_network_label')
                ? sf_crypto_pay_get_tron_network_label($environment)
                : 'TRON / TRC20';
            $reject_code = $order ? (string) $order->get_meta('_sf_crypto_reject_code', true) : '';
            $reject_message = $order ? (string) $order->get_meta('_sf_crypto_reject_reason', true) : '';

            return array(
                'order_id' => isset($invoice->order_id) ? (int) $invoice->order_id : 0,
                'invoice_id' => isset($invoice->invoice_id) ? (string) $invoice->invoice_id : '',
                'payment_method' => 'spatial_flow_crypto',
                'asset_code' => 'USDT',
                'network_code' => 'TRON',
                'chain_code' => $chain_code,
                'network_label' => $network_label,
                'environment' => $environment,
                'fiat_currency' => isset($invoice->fiat_currency) ? (string) $invoice->fiat_currency : '',
                'fiat_amount' => isset($invoice->fiat_amount) ? (string) $invoice->fiat_amount : '',
                'expected_amount_decimal' => isset($invoice->expected_amount_decimal) ? (string) $invoice->expected_amount_decimal : '',
                'receiver_address' => isset($invoice->receiver_address) ? (string) $invoice->receiver_address : '',
                'status' => isset($invoice->status) ? (string) $invoice->status : '',
                'expires_at' => null,
                'expiry_enforced' => false,
                'tx_hash' => !empty($invoice->tx_hash) ? (string) $invoice->tx_hash : null,
                'reject_code' => $reject_code ? sanitize_key(strtolower($reject_code)) : null,
                'reject_message' => $reject_message ? self::safe_error_message(strtolower($reject_code), $reject_message) : null,
                'sandbox' => $order && 'yes' === (string) $order->get_meta('_sf_crypto_sandbox_test', true),
                'order_received_url' => null,
            );
        }

        public static function actions($order, $invoice) {
            $is_paid = $order && $order->is_paid();
            $order_status = $order ? (string) $order->get_status() : '';
            $invoice_status = $invoice && isset($invoice->status) ? (string) $invoice->status : '';
            $terminal = in_array($order_status, array('cancelled', 'refunded', 'completed', 'trash'), true);
            $actionable_status = in_array($order_status, array('on-hold', 'pending'), true);
            $manual = 'manual_review' === $invoice_status;
            // WooCommerce paid state is the only customer-facing success
            // authority. An invoice-only paid_confirmed state is treated as a
            // reconciliation anomaly, never as permission to enter Step 04.
            $confirmed = (bool) $is_paid;
            $invoice_inconsistent = 'paid_confirmed' === $invoice_status && !$is_paid;

            return array(
                'can_create_invoice' => (bool) ($order && $actionable_status && !$terminal && !$is_paid && !$invoice),
                'can_submit_tx' => (bool) ($order && $actionable_status && $invoice && !$terminal && !$confirmed && !$manual && !$invoice_inconsistent && 'cancelled' !== $invoice_status),
                'can_refresh' => (bool) $order,
                'can_sandbox' => (bool) ($order && $invoice && !$terminal && !$confirmed && function_exists('sf_crypto_pay_is_sandbox_mode_enabled') && sf_crypto_pay_is_sandbox_mode_enabled() && get_current_user_id() && current_user_can('manage_woocommerce')),
                'can_enter_step_04' => (bool) $confirmed,
                'reload_for_canonical_result' => (bool) $confirmed,
                'recovery_mode' => 'reload_order_pay',
            );
        }

        private static function is_confirmed($order, $invoice) {
            unset($invoice);
            return (bool) ($order && $order->is_paid());
        }

        /**
         * Customer-safe English messages. Internal/provider details remain logs only.
         */
        public static function safe_error_message($code, $fallback = '') {
            $messages = array(
                'sf_crypto_token_malformed' => 'Payment workspace authorization is invalid. Reload the payment page.',
                'sf_crypto_token_bad_hmac' => 'Payment workspace authorization is invalid. Reload the payment page.',
                'sf_crypto_token_record_missing' => 'Payment workspace authorization expired. Reload the payment page.',
                'sf_crypto_token_expired' => 'Payment workspace authorization expired. Reload the payment page.',
                'sf_crypto_token_epoch_mismatch' => 'Payment workspace authorization expired. Reload the payment page.',
                'sf_crypto_workspace_disabled' => 'The crypto payment workspace is currently unavailable.',
                'sf_crypto_order_terminal' => 'This order can no longer accept payment.',
                'sf_crypto_order_paid' => 'This order has already been paid.',
                'sf_crypto_order_already_paid' => 'This order has already been paid.',
                'sf_crypto_wrong_gateway' => 'This payment workspace is not available for this order.',
                'sf_crypto_lock_busy' => 'This payment operation is already being processed. Try again shortly.',
                'invoice_create_failed' => 'The crypto payment invoice could not be created. Try again shortly.',
                'config_receiver_missing' => 'Crypto payment configuration is temporarily unavailable.',
                'config_receiver_invalid' => 'Crypto payment configuration is temporarily unavailable.',
                'config_token_contract_missing' => 'Crypto payment configuration is temporarily unavailable.',
                'invoice_mismatch' => 'The crypto payment invoice does not match this order.',
                'invoice_cancelled' => 'This crypto payment invoice is cancelled.',
                'invalid_format' => 'Enter a valid TRON transaction hash.',
                'receiver_mismatch' => 'This transaction was not sent to the payment address for this order.',
                'old_transaction' => 'This transaction occurred before this payment invoice was created and cannot be reused.',
                'wrong_token' => 'This transaction is not a valid USDT payment on the configured TRON network.',
                'amount_too_low' => 'The received amount is below the amount required for this order.',
                'duplicate_tx' => 'This transaction has already been used for another order.',
                'rate_limited' => 'Too many verification attempts. Please wait before trying again.',
                'tron_api_error' => 'Payment verification is temporarily unavailable. Please try again shortly.',
                'tron_api_invalid_response' => 'Payment verification is temporarily unavailable. Please try again shortly.',
                'not_found_or_unconfirmed' => 'This transaction has not been confirmed yet. Try again shortly.',
                'tx_not_found_or_unconfirmed' => 'This transaction has not been confirmed yet. Try again shortly.',
                'manual_review' => 'Payment verification requires store review. Please do not submit another transaction.',
                'same_origin_required' => 'This payment request must be sent from the payment page.',
                'rest_nonce_invalid' => 'Administrator authorization expired. Reload the payment page.',
            );

            $code = sanitize_key((string) $code);
            if (isset($messages[$code])) {
                return $messages[$code];
            }

            unset($fallback);
            return 'The payment request could not be completed. Please reload the payment page and try again.';
        }
    }
}
