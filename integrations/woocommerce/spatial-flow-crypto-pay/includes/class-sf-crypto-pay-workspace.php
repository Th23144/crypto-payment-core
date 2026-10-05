<?php
/**
 * Project 2 WooCommerce order-pay Workspace bootstrap boundary.
 *
 * BIG BATCH A keeps the accepted Step 2A/2B order-pay security boundary and
 * exposes the completed first-phase backend contract only after WooCommerce has
 * completed its authoritative order-pay validation sequence. Final Project 2
 * visual UI, QR, countdown/expiry behavior, automatic monitoring, and Step 04
 * remain outside this plugin batch.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('SF_Crypto_Pay_Workspace')) {
    final class SF_Crypto_Pay_Workspace {
        /**
         * Verified context exists only for the current PHP request.
         * It stores no raw WooCommerce Order Key.
         *
         * @var array|null
         */
        private static $verified_order_pay_context = null;

        /**
         * Request-local state consumed only by the dedicated Step 2B template.
         *
         * @var array|null
         */
        private static $template_state = null;

        /**
         * Register the bounded Step 2B integration hooks.
         *
         * - woocommerce_valid_order_statuses_for_payment: priority 10, 2 args.
         * - before_woocommerce_pay_form: priority 10, 3 args. This is the locked
         *   post-validation token-issuance boundary.
         * - woocommerce_locate_template: priority 99, 3 args, exact form-pay.php
         *   replacement only after verified request-local context exists.
         * - template_redirect: priority 5, bounded paid-result / flag-OFF bridge.
         * - wp_headers: priority 10, 1 arg, no-store / no-referrer for Crypto
         *   order-pay candidates without changing unrelated gateways/pages.
         *
         * @return void
         */
        public static function bootstrap() {
            if (!class_exists('SF_Crypto_Pay_Order_Guard')) {
                return;
            }

            add_filter(
                'woocommerce_valid_order_statuses_for_payment',
                array('SF_Crypto_Pay_Order_Guard', 'filter_valid_order_statuses_for_payment'),
                10,
                2
            );

            add_action(
                'before_woocommerce_pay_form',
                array(__CLASS__, 'establish_context_after_woocommerce_validation'),
                10,
                3
            );

            add_filter(
                'woocommerce_locate_template',
                array(__CLASS__, 'filter_locate_template'),
                99,
                3
            );

            add_action(
                'template_redirect',
                array(__CLASS__, 'handle_order_pay_early_redirects'),
                5
            );

            add_filter(
                'wp_headers',
                array(__CLASS__, 'filter_workspace_headers'),
                10,
                1
            );
        }

        /**
         * Detect whether the current request is the WooCommerce order-pay
         * endpoint for the supplied order. This is a request-shape helper only;
         * it never establishes Workspace authorization by itself.
         *
         * @param WC_Order $order WooCommerce order.
         * @return bool
         */
        public static function is_order_pay_request_for($order) {
            if (!class_exists('WC_Order') || !($order instanceof WC_Order)) {
                return false;
            }

            if (!function_exists('is_wc_endpoint_url') || !is_wc_endpoint_url('order-pay')) {
                return false;
            }

            $requested_order_id = absint(get_query_var('order-pay'));
            return $requested_order_id > 0 && $requested_order_id === (int) $order->get_id();
        }

        /**
         * Establish an in-request verified order-pay context.
         *
         * IMPORTANT: callers may invoke this only after WooCommerce has already
         * completed its normal order-pay order/key/customer/payability/stock/
         * guest-email checks. Step 2B invokes it only from
         * before_woocommerce_pay_form.
         *
         * The raw Order Key is compared in-memory and immediately reduced to a
         * one-way digest before anything is retained.
         *
         * @param WC_Order $order WooCommerce order already validated by WooCommerce.
         * @param string   $approved_order_key Raw key from the validated request, in-memory only.
         * @return array|WP_Error
         */
        public static function establish_verified_order_pay_context($order, $approved_order_key) {
            if (!self::is_order_pay_request_for($order)) {
                return new WP_Error('sf_crypto_not_order_pay_context', 'Current request is not the expected order-pay context.');
            }

            $eligible = class_exists('SF_Crypto_Pay_Order_Guard')
                ? SF_Crypto_Pay_Order_Guard::validate_workspace_order($order, true)
                : new WP_Error('sf_crypto_order_guard_unavailable', 'Order guard is unavailable.');

            if (is_wp_error($eligible)) {
                return $eligible;
            }

            $approved_order_key = (string) $approved_order_key;
            $current_order_key = (string) $order->get_order_key();
            if ('' === $approved_order_key || !hash_equals($current_order_key, $approved_order_key)) {
                return new WP_Error('sf_crypto_order_key_mismatch', 'Order-pay authorization context does not match this order.');
            }

            if (!class_exists('SF_Crypto_Pay_Workspace_Token')) {
                return new WP_Error('sf_crypto_workspace_token_unavailable', 'Workspace token service is unavailable.');
            }

            $order_key_digest = SF_Crypto_Pay_Workspace_Token::digest_order_key($approved_order_key);
            self::$verified_order_pay_context = array(
                'order_id' => (int) $order->get_id(),
                'gateway_id' => SF_Crypto_Pay_Order_Guard::GATEWAY_ID,
                'order_key_digest' => $order_key_digest,
                'established_at' => time(),
            );

            return self::$verified_order_pay_context;
        }

        /**
         * WooCommerce post-validation boundary.
         *
         * WC_Shortcode_Checkout::order_pay() has already validated the order,
         * Order Key, user/capability, needs-payment state, stock, and any Guest
         * Email Verification applicable to the current runtime before firing
         * before_woocommerce_pay_form. Only this callback establishes the
         * request-local verified context and issues the Step 2A Workspace Token.
         *
         * It intentionally prints no customer-visible markup.
         *
         * @param WC_Order $order WooCommerce-validated order.
         * @param string   $order_button_text WooCommerce button text (unused).
         * @param array    $available_gateways WooCommerce gateways (unused).
         * @return void
         */
        public static function establish_context_after_woocommerce_validation($order, $order_button_text, $available_gateways) {
            unset($order_button_text, $available_gateways);

            if (!class_exists('SF_Crypto_Pay_Order_Guard')
                || !SF_Crypto_Pay_Order_Guard::is_workspace_enabled()
                || !SF_Crypto_Pay_Order_Guard::is_crypto_order($order)) {
                return;
            }

            // Never issue more than one Workspace Token for the same order in a
            // single PHP request, even if a third party re-fires the action.
            if (is_array(self::$template_state)
                && isset(self::$template_state['order_id'])
                && (int) self::$template_state['order_id'] === (int) $order->get_id()) {
                return;
            }

            $eligible = SF_Crypto_Pay_Order_Guard::validate_workspace_order($order, true);
            if (is_wp_error($eligible)) {
                return;
            }

            $raw_order_key = self::get_request_order_key();
            $context = self::establish_verified_order_pay_context($order, $raw_order_key);
            unset($raw_order_key);

            if (is_wp_error($context)) {
                return;
            }

            $auth_context = self::resolve_auth_context($order);
            if (is_wp_error($auth_context)) {
                self::set_bootstrap_unavailable_state($order);
                return;
            }

            $issued = class_exists('SF_Crypto_Pay_Workspace_Token')
                ? SF_Crypto_Pay_Workspace_Token::issue_from_verified_context($auth_context)
                : new WP_Error('sf_crypto_workspace_token_unavailable', 'Workspace token service is unavailable.');

            if (is_wp_error($issued)
                || !is_array($issued)
                || empty($issued['token'])
                || empty($issued['expires_at'])
                || empty($issued['auth_context'])) {
                self::set_bootstrap_unavailable_state($order);
                return;
            }

            $order_id = (int) $order->get_id();
            $rest_base = function_exists('rest_url') ? rest_url('sf-crypto/v1') : '';
            $bootstrap = array(
                'schema' => 'sf_crypto_workspace_bootstrap',
                'version' => 2,
                'order_id' => $order_id,
                'order_number' => (string) $order->get_order_number(),
                'order_status' => (string) $order->get_status(),
                'gateway_id' => SF_Crypto_Pay_Order_Guard::GATEWAY_ID,
                'workspace_token' => (string) $issued['token'],
                'auth_context' => (string) $issued['auth_context'],
                'token_expires_at' => (int) $issued['expires_at'],
                'feature_epoch' => class_exists('SF_Crypto_Pay_Workspace_Token')
                    ? (int) SF_Crypto_Pay_Workspace_Token::get_feature_epoch()
                    : max(1, absint(get_option(SF_CRYPTO_PAY_WORKSPACE_EPOCH_OPTION, 1))),
                'phase' => 'backend_ready',
                'rest_base_url' => $rest_base,
                'routes' => array(
                    'workspace' => $rest_base ? trailingslashit($rest_base) . 'orders/' . $order_id . '/workspace' : '',
                    'invoice' => $rest_base ? trailingslashit($rest_base) . 'orders/' . $order_id . '/invoice' : '',
                    'payment_status' => $rest_base ? trailingslashit($rest_base) . 'orders/' . $order_id . '/payment-status' : '',
                    'transaction_template' => $rest_base ? trailingslashit($rest_base) . 'orders/' . $order_id . '/invoices/{invoice_id}/transactions' : '',
                    'sandbox_template' => $rest_base ? trailingslashit($rest_base) . 'orders/' . $order_id . '/invoices/{invoice_id}/sandbox-success' : '',
                ),
                'actions' => array(
                    'manual_tx_hash_required' => true,
                    'automatic_chain_monitoring' => false,
                    'reload_for_canonical_result' => true,
                ),
            );

            // WordPress REST cookie authentication requires X-WP-Nonce to
            // preserve the current logged-in user identity. Expose it for both
            // customer and manager actors; guest requests use only the opaque
            // Workspace Token plus the same-origin write boundary.
            if ('guest' !== (string) $issued['auth_context'] && function_exists('wp_create_nonce')) {
                $bootstrap['wp_rest_nonce'] = wp_create_nonce('wp_rest');
            }

            self::$template_state = array(
                'order_id' => $order_id,
                'ready' => true,
                'message' => 'Crypto Workspace backend authorization is ready.',
                'bootstrap' => $bootstrap,
            );
        }

        /**
         * Replace WooCommerce checkout/form-pay.php only for the exact verified
         * Crypto order established by the post-validation action above.
         *
         * Priority: 99. Accepted arguments: 3.
         *
         * @param string $template Located template path.
         * @param string $template_name Requested WooCommerce template name.
         * @param string $template_path WooCommerce template path (unused).
         * @return string
         */
        public static function filter_locate_template($template, $template_name, $template_path) {
            unset($template_path);

            if ('checkout/form-pay.php' !== (string) $template_name) {
                return $template;
            }

            if (!class_exists('SF_Crypto_Pay_Order_Guard') || !SF_Crypto_Pay_Order_Guard::is_workspace_enabled()) {
                return $template;
            }

            $context = self::get_verified_order_pay_context();
            $state = self::get_template_state();
            if (!is_array($context)
                || !is_array($state)
                || empty($context['order_id'])
                || empty($state['order_id'])
                || (int) $context['order_id'] !== (int) $state['order_id']) {
                return $template;
            }

            $order = function_exists('wc_get_order') ? wc_get_order((int) $context['order_id']) : false;
            if (!SF_Crypto_Pay_Order_Guard::is_crypto_order($order)
                || !self::is_order_pay_request_for($order)) {
                return $template;
            }

            $custom_template = SF_CRYPTO_PAY_DIR . 'templates/crypto-order-pay-workspace.php';
            return is_readable($custom_template) ? $custom_template : $template;
        }

        /**
         * Apply no-store/no-referrer only to a Crypto order-pay candidate.
         * This may run before final Workspace authorization and therefore does
         * not trust the candidate as an authorization signal.
         *
         * Priority: 10. Accepted arguments: 1.
         *
         * @param array $headers WordPress response headers.
         * @return array
         */
        public static function filter_workspace_headers($headers) {
            if (!is_array($headers) || !self::get_order_pay_request_crypto_order()) {
                return $headers;
            }

            $headers['Cache-Control'] = 'no-store, private';
            $headers['Referrer-Policy'] = 'no-referrer';
            return $headers;
        }

        /**
         * Handle only two bounded pre-render redirects:
         * 1) valid-key paid Crypto order-pay -> canonical order-received URL;
         * 2) Feature Flag OFF + valid-key unpaid legacy-eligible Crypto order-pay
         *    -> the accepted legacy /crypto-pay/ route for the same order.
         *
         * No Workspace Token is issued here.
         *
         * @return void
         */
        public static function handle_order_pay_early_redirects() {
            $order = self::get_order_pay_request_crypto_order();
            if (!$order) {
                return;
            }

            $raw_order_key = self::get_request_order_key();
            $redirect = self::resolve_order_pay_early_redirect($order, $raw_order_key);
            unset($raw_order_key);

            if (!$redirect) {
                return;
            }

            wp_safe_redirect($redirect);
            exit;
        }

        /**
         * Pure-ish redirect decision helper used by bounded tests.
         *
         * @param WC_Order $order Crypto order from the current order-pay request.
         * @param string   $request_order_key Raw request key, in-memory only.
         * @return string|false
         */
        public static function resolve_order_pay_early_redirect($order, $request_order_key) {
            if (!class_exists('SF_Crypto_Pay_Order_Guard')
                || !SF_Crypto_Pay_Order_Guard::is_crypto_order($order)
                || !self::is_order_pay_request_for($order)) {
                return false;
            }

            $request_order_key = (string) $request_order_key;
            $server_order_key = (string) $order->get_order_key();
            if ('' === $request_order_key || !hash_equals($server_order_key, $request_order_key)) {
                return false;
            }

            if ($order->is_paid()) {
                return $order->get_checkout_order_received_url();
            }

            if (SF_Crypto_Pay_Order_Guard::is_workspace_enabled()) {
                return false;
            }

            $eligible = SF_Crypto_Pay_Order_Guard::validate_workspace_order($order, false);
            if (is_wp_error($eligible)) {
                return false;
            }

            return self::build_legacy_crypto_pay_url($order);
        }

        /**
         * Return the current request's verified order-pay context.
         *
         * @return array|null
         */
        public static function get_verified_order_pay_context() {
            return is_array(self::$verified_order_pay_context)
                ? self::$verified_order_pay_context
                : null;
        }

        /**
         * Return request-local state for the dedicated plugin template.
         *
         * @return array|null
         */
        public static function get_template_state() {
            return is_array(self::$template_state) ? self::$template_state : null;
        }

        /**
         * Clear the in-request context. Primarily useful for bounded tests.
         *
         * @return void
         */
        public static function clear_verified_order_pay_context() {
            self::$verified_order_pay_context = null;
        }

        /**
         * Clear all request-local Step 2B state. Used by bounded tests only.
         *
         * @return void
         */
        public static function clear_request_state() {
            self::$verified_order_pay_context = null;
            self::$template_state = null;
        }

        /**
         * Resolve the Step 2A actor binding without weakening WooCommerce's
         * preceding validation.
         *
         * @param WC_Order $order Validated order.
         * @return string|WP_Error
         */
        private static function resolve_auth_context($order) {
            $current_user_id = get_current_user_id();
            $order_customer_id = (int) $order->get_customer_id();

            if ($current_user_id && current_user_can('manage_woocommerce')) {
                return 'manager';
            }

            if ($current_user_id && $order_customer_id && $current_user_id === $order_customer_id) {
                return 'customer';
            }

            if (!$current_user_id && 0 === $order_customer_id) {
                return 'guest';
            }

            return new WP_Error('sf_crypto_workspace_actor_unavailable', 'Workspace actor authorization is unavailable.');
        }

        /**
         * Store a customer-safe fail-closed template state after WooCommerce has
         * validated the order but Workspace Token issuance cannot complete.
         *
         * @param WC_Order $order Validated order.
         * @return void
         */
        private static function set_bootstrap_unavailable_state($order) {
            self::$template_state = array(
                'order_id' => (int) $order->get_id(),
                'ready' => false,
                'message' => 'Payment workspace authorization is temporarily unavailable. Please refresh the page.',
                'bootstrap' => array(
                    'schema' => 'sf_crypto_workspace_bootstrap',
                    'version' => 2,
                    'order_id' => (int) $order->get_id(),
                    'order_number' => (string) $order->get_order_number(),
                    'order_status' => (string) $order->get_status(),
                    'gateway_id' => SF_Crypto_Pay_Order_Guard::GATEWAY_ID,
                    'workspace_token' => null,
                    'auth_context' => null,
                    'token_expires_at' => null,
                    'feature_epoch' => class_exists('SF_Crypto_Pay_Workspace_Token')
                        ? (int) SF_Crypto_Pay_Workspace_Token::get_feature_epoch()
                        : max(1, absint(get_option(SF_CRYPTO_PAY_WORKSPACE_EPOCH_OPTION, 1))),
                    'phase' => 'backend_unavailable',
                ),
            );
        }

        /**
         * Return the current order-pay request's Crypto order, without treating
         * request shape as authorization.
         *
         * @return WC_Order|false
         */
        private static function get_order_pay_request_crypto_order() {
            if (!function_exists('is_wc_endpoint_url') || !is_wc_endpoint_url('order-pay')) {
                return false;
            }

            $order_id = absint(get_query_var('order-pay'));
            if (!$order_id || !function_exists('wc_get_order')) {
                return false;
            }

            $order = wc_get_order($order_id);
            return class_exists('SF_Crypto_Pay_Order_Guard') && SF_Crypto_Pay_Order_Guard::is_crypto_order($order)
                ? $order
                : false;
        }

        /**
         * Read the raw WooCommerce Order Key for in-memory verification only.
         * It is never retained in Workspace context, bootstrap JSON, token
         * server records, logs, or analytics.
         *
         * @return string
         */
        private static function get_request_order_key() {
            if (!isset($_GET['key'])) {
                return '';
            }

            $value = wp_unslash($_GET['key']);
            return function_exists('wc_clean')
                ? (string) wc_clean($value)
                : (string) sanitize_text_field($value);
        }

        /**
         * Build the accepted V0.2.7 legacy payment-page URL.
         *
         * @param WC_Order $order WooCommerce order.
         * @return string
         */
        private static function build_legacy_crypto_pay_url($order) {
            $page_id = get_option('sf_crypto_pay_page_id');
            $pay_url = $page_id ? get_permalink($page_id) : home_url('/crypto-pay/');

            return add_query_arg(array(
                'order_id' => $order->get_id(),
                'key' => $order->get_order_key(),
            ), $pay_url);
        }
    }
}
