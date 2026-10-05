<?php
/**
 * Shared Project 2 crypto invoice service.
 *
 * Owns current-invoice lookup, idempotent create/reuse, invoice state updates,
 * and terminal-order synchronization. It deliberately does not implement an
 * operational expiry lifecycle in this release.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('SF_Crypto_Pay_Invoice_Service')) {
    final class SF_Crypto_Pay_Invoice_Service {
        /**
         * Register bounded order terminal-state synchronization hooks.
         *
         * @return void
         */
        public static function bootstrap() {
            add_action('woocommerce_order_status_cancelled', array(__CLASS__, 'mark_cancelled_for_order'), 10, 1);
            add_action('woocommerce_order_status_refunded', array(__CLASS__, 'mark_cancelled_for_order'), 10, 1);
        }

        /**
         * Return the latest invoice for an order.
         *
         * @param int $order_id WooCommerce order ID.
         * @return object|null
         */
        public static function get_current_invoice($order_id) {
            global $wpdb;

            $order_id = absint($order_id);
            if (!$order_id) {
                return null;
            }

            $table = $wpdb->prefix . 'sf_crypto_invoices';
            return $wpdb->get_row(
                $wpdb->prepare("SELECT * FROM {$table} WHERE order_id = %d ORDER BY id DESC LIMIT 1", $order_id)
            );
        }

        /**
         * Return an invoice by public invoice ID, optionally bound to an order.
         *
         * @param string $invoice_id Public invoice identifier.
         * @param int    $order_id Optional order binding.
         * @return object|null
         */
        public static function get_invoice($invoice_id, $order_id = 0) {
            global $wpdb;

            $invoice_id = sanitize_text_field((string) $invoice_id);
            if ('' === $invoice_id) {
                return null;
            }

            $table = $wpdb->prefix . 'sf_crypto_invoices';
            if ($order_id) {
                return $wpdb->get_row(
                    $wpdb->prepare(
                        "SELECT * FROM {$table} WHERE invoice_id = %s AND order_id = %d LIMIT 1",
                        $invoice_id,
                        absint($order_id)
                    )
                );
            }

            return $wpdb->get_row(
                $wpdb->prepare("SELECT * FROM {$table} WHERE invoice_id = %s LIMIT 1", $invoice_id)
            );
        }

        /**
         * Create or reuse the single active invoice for an unpaid Crypto order.
         *
         * @param WC_Order $order WooCommerce order.
         * @return array|WP_Error {invoice, created}.
         */
        public static function create_or_reuse($order) {
            if (!class_exists('SF_Crypto_Pay_Order_Guard')) {
                return new WP_Error('sf_crypto_order_guard_unavailable', 'Order guard is unavailable.');
            }

            $eligible = SF_Crypto_Pay_Order_Guard::validate_workspace_order($order, false);
            if (is_wp_error($eligible)) {
                return $eligible;
            }

            if (!class_exists('SF_Crypto_Pay_Order_Lock')) {
                return new WP_Error('sf_crypto_lock_unavailable', 'Payment write lock is unavailable.');
            }

            // M5 authoritative creation path. The common application service owns
            // Payment/Invoice creation and idempotency; this Woo adapter supplies
            // configuration plus legacy persistence columns. The lock inside the
            // Core adapter serializes competing create requests, so we do not wrap
            // this path in another Woo advisory lock.
            if (class_exists('SF_Crypto_Pay_Core_Application') && SF_Crypto_Pay_Core_Application::available()) {
                return self::create_or_reuse_via_core($order);
            }

            $order_id = (int) $order->get_id();
            return SF_Crypto_Pay_Order_Lock::with_lock($order_id, function () use ($order_id) {
                $fresh_order = function_exists('wc_get_order') ? wc_get_order($order_id) : false;
                $eligible = class_exists('SF_Crypto_Pay_Order_Guard')
                    ? SF_Crypto_Pay_Order_Guard::validate_workspace_order($fresh_order, false)
                    : new WP_Error('sf_crypto_order_guard_unavailable', 'Order guard is unavailable.');

                if (is_wp_error($eligible)) {
                    return $eligible;
                }

                $existing = self::get_current_invoice($order_id);
                if ($existing && 'paid_confirmed' === (string) $existing->status && !$fresh_order->is_paid()) {
                    return new WP_Error('manual_review', 'Crypto invoice requires store review before another payment operation.');
                }
                if ($existing && self::is_reusable_status($existing->status)) {
                    return array('invoice' => $existing, 'created' => false);
                }

                $settings = get_option('woocommerce_spatial_flow_crypto_settings', array());
                $receiver = isset($settings['receiver_address']) ? trim((string) $settings['receiver_address']) : '';
                if ('' === $receiver) {
                    return new WP_Error('config_receiver_missing', 'Crypto receiver address is not configured.');
                }

                if (function_exists('sf_crypto_pay_normalize_tron_address_to_hex')
                    && !sf_crypto_pay_normalize_tron_address_to_hex($receiver)) {
                    return new WP_Error('config_receiver_invalid', 'Crypto receiver address is not valid.');
                }

                $tron_mode = function_exists('sf_crypto_pay_get_tron_network_mode')
                    ? sf_crypto_pay_get_tron_network_mode($settings)
                    : 'mainnet';
                $chain_code = function_exists('sf_crypto_pay_get_tron_chain_code')
                    ? sf_crypto_pay_get_tron_chain_code($tron_mode)
                    : 'TRON';

                if (function_exists('sf_crypto_pay_get_usdt_contract_hex')
                    && !sf_crypto_pay_get_usdt_contract_hex($settings, $tron_mode)) {
                    return new WP_Error('config_token_contract_missing', 'USDT contract configuration is missing for this TRON environment.');
                }

                $amount_decimal = (string) $fresh_order->get_total();
                $amount_raw = self::decimal_to_usdt_raw($amount_decimal);
                if (is_wp_error($amount_raw)) {
                    return $amount_raw;
                }

                $invoice_id = 'inv_' . $order_id . '_' . wp_generate_password(10, false, false);
                $expiry_minutes = isset($settings['expiry_minutes']) ? max(5, absint($settings['expiry_minutes'])) : 30;
                // Stored for schema/backward compatibility only. No automatic
                // expiry, countdown, or replacement-invoice behavior is active.
                $expires_at = gmdate('Y-m-d H:i:s', time() + ($expiry_minutes * 60));

                global $wpdb;
                $table = $wpdb->prefix . 'sf_crypto_invoices';
                $inserted = $wpdb->insert($table, array(
                    'invoice_id'              => $invoice_id,
                    'order_id'                => $order_id,
                    'chain_code'              => $chain_code,
                    'token_code'              => 'USDT',
                    'fiat_currency'           => $fresh_order->get_currency(),
                    'fiat_amount'             => $amount_decimal,
                    'expected_amount_decimal' => $amount_decimal,
                    'expected_amount_raw'     => $amount_raw,
                    'receiver_address'        => $receiver,
                    'status'                  => 'waiting_payment',
                    'expires_at'              => $expires_at,
                    'customer_email'          => $fresh_order->get_billing_email(),
                    'created_at'              => current_time('mysql'),
                    'updated_at'              => current_time('mysql'),
                ));

                if (false === $inserted) {
                    // Recover gracefully if another path completed a write just
                    // before this insert despite a nonstandard database layer.
                    $raced = self::get_current_invoice($order_id);
                    if ($raced && self::is_reusable_status($raced->status)) {
                        return array('invoice' => $raced, 'created' => false);
                    }
                    return new WP_Error('invoice_create_failed', 'Unable to create the crypto payment invoice.');
                }

                $fresh_order->update_meta_data('_sf_crypto_invoice_id', $invoice_id);
                $fresh_order->update_meta_data('_sf_crypto_chain', $chain_code);
                $fresh_order->update_meta_data('_sf_crypto_token', 'USDT');
                $fresh_order->update_meta_data('_sf_crypto_expected_amount', $amount_decimal);
                $fresh_order->update_meta_data('_sf_crypto_receiver_address', $receiver);
                $fresh_order->update_meta_data('_sf_crypto_status', 'waiting_payment');
                $fresh_order->save();

                $fresh_order->add_order_note('Crypto invoice created: ' . $invoice_id);
                if (function_exists('sf_crypto_pay_log')) {
                    $label = function_exists('sf_crypto_pay_get_tron_network_label')
                        ? sf_crypto_pay_get_tron_network_label($tron_mode)
                        : 'TRON / TRC20';
                    sf_crypto_pay_log($invoice_id, $order_id, 'invoice_created', 'Invoice created for ' . $label . ' USDT payment.');
                }

                $invoice = self::get_invoice($invoice_id, $order_id);
                return $invoice
                    ? array('invoice' => $invoice, 'created' => true)
                    : new WP_Error('invoice_reload_failed', 'Crypto invoice was created but could not be reloaded.');
            });
        }


        /**
         * Create/reuse the legacy Woo invoice through Core's create application
         * flow while preserving V0.3.0 identifiers and auxiliary table columns.
         *
         * @return array|WP_Error {invoice, created}.
         */
        private static function create_or_reuse_via_core($order) {
            $order_id = (int) $order->get_id();
            $fresh_order = function_exists('wc_get_order') ? wc_get_order($order_id) : $order;
            $eligible = class_exists('SF_Crypto_Pay_Order_Guard')
                ? SF_Crypto_Pay_Order_Guard::validate_workspace_order($fresh_order, false)
                : new WP_Error('sf_crypto_order_guard_unavailable', 'Order guard is unavailable.');
            if (is_wp_error($eligible)) {
                return $eligible;
            }

            $existing = self::get_current_invoice($order_id);
            if ($existing && 'paid_confirmed' === (string) $existing->status && !$fresh_order->is_paid()) {
                return new WP_Error('manual_review', 'Crypto invoice requires store review before another payment operation.');
            }
            if ($existing && self::is_reusable_status($existing->status)) {
                return array('invoice' => $existing, 'created' => false);
            }

            $settings = get_option('woocommerce_spatial_flow_crypto_settings', array());
            $receiver = isset($settings['receiver_address']) ? trim((string) $settings['receiver_address']) : '';
            if ('' === $receiver) {
                return new WP_Error('config_receiver_missing', 'Crypto receiver address is not configured.');
            }
            if (function_exists('sf_crypto_pay_normalize_tron_address_to_hex')
                && !sf_crypto_pay_normalize_tron_address_to_hex($receiver)) {
                return new WP_Error('config_receiver_invalid', 'Crypto receiver address is not valid.');
            }

            $tron_mode = function_exists('sf_crypto_pay_get_tron_network_mode')
                ? sf_crypto_pay_get_tron_network_mode($settings)
                : 'mainnet';
            $chain_code = function_exists('sf_crypto_pay_get_tron_chain_code')
                ? sf_crypto_pay_get_tron_chain_code($tron_mode)
                : 'TRON';
            if (function_exists('sf_crypto_pay_get_usdt_contract_hex')
                && !sf_crypto_pay_get_usdt_contract_hex($settings, $tron_mode)) {
                return new WP_Error('config_token_contract_missing', 'USDT contract configuration is missing for this TRON environment.');
            }

            $amount_decimal = (string) $fresh_order->get_total();
            $amount_raw = self::decimal_to_usdt_raw($amount_decimal);
            if (is_wp_error($amount_raw)) {
                return $amount_raw;
            }

            $invoice_id = 'inv_' . $order_id . '_' . wp_generate_password(10, false, false);
            $expiry_minutes = isset($settings['expiry_minutes']) ? max(5, absint($settings['expiry_minutes'])) : 30;
            $expires_at = gmdate('Y-m-d H:i:s', time() + ($expiry_minutes * 60));

            $result = SF_Crypto_Pay_Core_Application::create_payment($fresh_order, array(
                'invoice_id' => $invoice_id,
                'chain_code' => $chain_code,
                'token_code' => 'USDT',
                'token_decimals' => 6,
                'expected_amount_raw' => $amount_raw,
                'receiver_address' => $receiver,
                'fiat_currency' => $fresh_order->get_currency(),
                'fiat_amount' => $amount_decimal,
                'expires_at' => $expires_at,
                'customer_email' => $fresh_order->get_billing_email(),
            ));
            if (is_wp_error($result)) {
                return $result;
            }

            $created = isset($result->code) && 'payment_created' === (string) $result->code;
            $core_payment = isset($result->payment) ? $result->payment : null;
            $resolved_invoice_id = $core_payment && method_exists($core_payment, 'invoice')
                ? (string) $core_payment->invoice()->id()
                : $invoice_id;
            $invoice = self::get_invoice($resolved_invoice_id, $order_id);
            if (!$invoice) {
                return new WP_Error('invoice_reload_failed', 'Crypto invoice was created but could not be reloaded.');
            }
            if ('paid_confirmed' === (string) $invoice->status && !$fresh_order->is_paid()) {
                return new WP_Error('manual_review', 'Crypto invoice requires store review before another payment operation.');
            }

            if ($created) {
                $fresh_order->add_order_note('Crypto invoice created: ' . $resolved_invoice_id);
                $fresh_order->save();
                if (function_exists('sf_crypto_pay_log')) {
                    $label = function_exists('sf_crypto_pay_get_tron_network_label')
                        ? sf_crypto_pay_get_tron_network_label($tron_mode)
                        : 'TRON / TRC20';
                    sf_crypto_pay_log($resolved_invoice_id, $order_id, 'invoice_created', 'Invoice created for ' . $label . ' USDT payment through Crypto Payment Core.');
                }
            }

            return array('invoice' => $invoice, 'created' => $created);
        }

        /**
         * Persist a first-phase invoice status and update timestamp.
         *
         * @param string $invoice_id Invoice ID.
         * @param string $status Allowed status.
         * @param array  $extra Additional table columns.
         * @return bool
         */
        public static function update_status($invoice_id, $status, $extra = array()) {
            global $wpdb;

            $allowed = array('waiting_payment', 'verification_failed', 'manual_review', 'cancelled', 'paid_confirmed');
            $status = sanitize_key((string) $status);
            if (!in_array($status, $allowed, true)) {
                return false;
            }

            $data = is_array($extra) ? $extra : array();
            $data['status'] = $status;
            $data['updated_at'] = current_time('mysql');

            $table = $wpdb->prefix . 'sf_crypto_invoices';
            return false !== $wpdb->update(
                $table,
                $data,
                array('invoice_id' => sanitize_text_field((string) $invoice_id))
            );
        }

        /**
         * Mark an unpaid current invoice cancelled when WooCommerce transitions
         * the order to cancelled/refunded.
         *
         * @param int $order_id WooCommerce order ID.
         * @return void
         */
        public static function mark_cancelled_for_order($order_id) {
            $order_id = absint($order_id);
            if (!$order_id
                || !class_exists('SF_Crypto_Pay_Order_Guard')
                || !class_exists('SF_Crypto_Pay_Order_Lock')) {
                return;
            }

            SF_Crypto_Pay_Order_Lock::with_lock($order_id, function () use ($order_id) {
                $order = function_exists('wc_get_order') ? wc_get_order($order_id) : false;
                if (!SF_Crypto_Pay_Order_Guard::is_crypto_order($order) || $order->is_paid()) {
                    return;
                }

                $invoice = self::get_current_invoice($order_id);
                if (!$invoice || 'paid_confirmed' === (string) $invoice->status) {
                    return;
                }

                self::update_status($invoice->invoice_id, 'cancelled');
                $order->update_meta_data('_sf_crypto_status', 'cancelled');
                $order->save();
            });
        }

        /**
         * Return whether an existing invoice remains the single reusable invoice.
         *
         * @param string $status Invoice status.
         * @return bool
         */
        public static function is_reusable_status($status) {
            return in_array(
                (string) $status,
                array('waiting_payment', 'verification_failed', 'manual_review', 'paid_confirmed', 'tx_submitted'),
                true
            );
        }

        /**
         * Convert a decimal order amount into six-decimal USDT raw units without
         * using binary floating-point arithmetic.
         *
         * @param string $amount_decimal Decimal amount.
         * @return string|WP_Error
         */
        private static function decimal_to_usdt_raw($amount_decimal) {
            $normalized = trim((string) $amount_decimal);
            if (!preg_match('/^([0-9]+)(?:\.([0-9]+))?$/', $normalized, $matches)) {
                return new WP_Error('amount_parse_failed', 'Order amount could not be converted to USDT units.');
            }

            $whole = ltrim($matches[1], '0');
            $whole = '' === $whole ? '0' : $whole;
            $fraction = isset($matches[2]) ? $matches[2] : '';
            if (strlen($fraction) > 6) {
                $round_digit = (int) $fraction[6];
                $fraction = substr($fraction, 0, 6);
            } else {
                $round_digit = 0;
            }
            $fraction = str_pad($fraction, 6, '0');

            $raw = ltrim($whole . $fraction, '0');
            $raw = '' === $raw ? '0' : $raw;

            if ($round_digit >= 5) {
                $raw = self::increment_integer_string($raw);
            }

            return $raw;
        }

        /**
         * Increment an unsigned decimal integer string.
         *
         * @param string $value Decimal integer string.
         * @return string
         */
        private static function increment_integer_string($value) {
            $digits = str_split((string) $value);
            $carry = 1;
            for ($i = count($digits) - 1; $i >= 0 && $carry; $i--) {
                $next = ((int) $digits[$i]) + $carry;
                $digits[$i] = (string) ($next % 10);
                $carry = $next >= 10 ? 1 : 0;
            }
            if ($carry) {
                array_unshift($digits, '1');
            }
            return implode('', $digits);
        }
    }
}
