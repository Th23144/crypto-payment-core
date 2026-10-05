<?php
/**
 * Project 2 Crypto Workspace REST controller.
 *
 * All routes are same-origin, feature-flagged, order-scoped, and authorized by
 * the short-lived X-SF-Workspace-Token issued only after WooCommerce order-pay
 * validation. No route accepts the raw WooCommerce Order Key.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('SF_Crypto_Pay_REST_Controller')) {
    final class SF_Crypto_Pay_REST_Controller {
        const NAMESPACE_NAME = 'sf-crypto/v1';
        const TOKEN_HEADER = 'X-SF-Workspace-Token';

        public static function bootstrap() {
            add_action('rest_api_init', array(__CLASS__, 'register_routes'));
        }

        public static function register_routes() {
            register_rest_route(self::NAMESPACE_NAME, '/orders/(?P<order_id>\d+)/workspace', array(
                'methods' => WP_REST_Server::READABLE,
                'callback' => array(__CLASS__, 'get_workspace'),
                'permission_callback' => array(__CLASS__, 'permission_workspace_read'),
            ));

            register_rest_route(self::NAMESPACE_NAME, '/orders/(?P<order_id>\d+)/invoice', array(
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => array(__CLASS__, 'create_invoice'),
                'permission_callback' => array(__CLASS__, 'permission_workspace_write'),
            ));

            register_rest_route(self::NAMESPACE_NAME, '/orders/(?P<order_id>\d+)/payment-status', array(
                'methods' => WP_REST_Server::READABLE,
                'callback' => array(__CLASS__, 'get_payment_status'),
                'permission_callback' => array(__CLASS__, 'permission_workspace_read'),
            ));

            register_rest_route(self::NAMESPACE_NAME, '/orders/(?P<order_id>\d+)/invoices/(?P<invoice_id>[A-Za-z0-9_\-]+)/transactions', array(
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => array(__CLASS__, 'submit_transaction'),
                'permission_callback' => array(__CLASS__, 'permission_workspace_write'),
            ));

            register_rest_route(self::NAMESPACE_NAME, '/orders/(?P<order_id>\d+)/invoices/(?P<invoice_id>[A-Za-z0-9_\-]+)/sandbox-success', array(
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => array(__CLASS__, 'sandbox_success'),
                'permission_callback' => array(__CLASS__, 'permission_sandbox'),
            ));
        }

        /**
         * Read permission: token + order binding. Terminal state is allowed so
         * a second tab can learn that another tab completed/cancelled payment.
         */
        public static function permission_workspace_read($request) {
            return self::authorize($request, false, false);
        }

        /**
         * Write permission: token + exact same-origin request protection.
         * The service layer remains authoritative for paid/terminal idempotency.
         */
        public static function permission_workspace_write($request) {
            return self::authorize($request, true, false);
        }

        /**
         * Sandbox additionally requires a current WordPress REST nonce and the
         * manage_woocommerce capability. Workspace Token alone is insufficient.
         */
        public static function permission_sandbox($request) {
            $authorized = self::authorize($request, true, true);
            if (is_wp_error($authorized)) {
                return $authorized;
            }

            if (!is_user_logged_in() || !current_user_can('manage_woocommerce')) {
                return self::permission_error('sf_crypto_manager_required', 'WooCommerce manager permission is required.', 403);
            }

            $nonce = (string) $request->get_header('X-WP-Nonce');
            if ('' === $nonce || !wp_verify_nonce($nonce, 'wp_rest')) {
                return self::permission_error('rest_nonce_invalid', 'Administrator authorization expired.', 403);
            }

            if (!function_exists('sf_crypto_pay_is_sandbox_mode_enabled') || !sf_crypto_pay_is_sandbox_mode_enabled()) {
                return self::permission_error('sandbox_disabled', 'Sandbox mode is disabled.', 403);
            }

            return true;
        }

        private static function authorize($request, $require_same_origin, $manager_required) {
            unset($manager_required);

            if (!class_exists('SF_Crypto_Pay_Order_Guard') || !SF_Crypto_Pay_Order_Guard::is_workspace_enabled()) {
                return self::permission_error('sf_crypto_workspace_disabled', 'Project 2 Crypto Workspace is disabled.', 404);
            }

            if ($require_same_origin) {
                $origin_ok = self::validate_same_origin($request);
                if (is_wp_error($origin_ok)) {
                    return $origin_ok;
                }
            }

            $order_id = absint($request->get_param('order_id'));
            $token = trim((string) $request->get_header(self::TOKEN_HEADER));
            if (!$order_id || '' === $token || !class_exists('SF_Crypto_Pay_Workspace_Token')) {
                return self::permission_error('sf_crypto_token_missing', 'Payment workspace authorization is required.', 401);
            }

            // Binding validation intentionally permits terminal/readback states;
            // each write service performs its own authoritative actionability
            // check and idempotency logic.
            $validated = SF_Crypto_Pay_Workspace_Token::validate($token, $order_id, true);
            if (is_wp_error($validated)) {
                return self::permission_error($validated->get_error_code(), $validated->get_error_message(), 401);
            }

            $request->set_param('_sf_crypto_auth', $validated);
            return true;
        }

        /**
         * Require an exact same-origin browser context for all mutating routes.
         * No CORS relaxation is registered by this plugin.
         */
        private static function validate_same_origin($request) {
            $sec_fetch_site = strtolower(trim((string) $request->get_header('Sec-Fetch-Site')));
            if ($sec_fetch_site && 'same-origin' !== $sec_fetch_site) {
                return self::permission_error('same_origin_required', 'This payment request must come from the payment page.', 403);
            }

            $candidate = trim((string) $request->get_header('Origin'));
            if ('' === $candidate) {
                $candidate = trim((string) $request->get_header('Referer'));
            }
            if ('' === $candidate || !self::origin_matches_site($candidate)) {
                return self::permission_error('same_origin_required', 'This payment request must come from the payment page.', 403);
            }

            return true;
        }

        private static function origin_matches_site($url) {
            $site = wp_parse_url(home_url('/'));
            $candidate = wp_parse_url((string) $url);
            if (!is_array($site) || !is_array($candidate)) {
                return false;
            }

            $site_scheme = isset($site['scheme']) ? strtolower((string) $site['scheme']) : '';
            $site_host = isset($site['host']) ? strtolower((string) $site['host']) : '';
            $site_port = isset($site['port']) ? (int) $site['port'] : self::default_port($site_scheme);
            $candidate_scheme = isset($candidate['scheme']) ? strtolower((string) $candidate['scheme']) : '';
            $candidate_host = isset($candidate['host']) ? strtolower((string) $candidate['host']) : '';
            $candidate_port = isset($candidate['port']) ? (int) $candidate['port'] : self::default_port($candidate_scheme);

            return $site_scheme === $candidate_scheme
                && $site_host === $candidate_host
                && $site_port === $candidate_port;
        }

        private static function default_port($scheme) {
            return 'https' === $scheme ? 443 : ('http' === $scheme ? 80 : 0);
        }

        public static function get_workspace($request) {
            $context = self::request_context($request);
            $order = $context['order'];
            $invoice = class_exists('SF_Crypto_Pay_Invoice_Service')
                ? SF_Crypto_Pay_Invoice_Service::get_current_invoice($order->get_id())
                : null;

            if ($order->is_paid()) {
                return SF_Crypto_Pay_Response::rest(
                    SF_Crypto_Pay_Response::payload(true, 'payment_confirmed', 'Payment confirmed.', false, $order, $invoice),
                    200
                );
            }

            if ($invoice && 'paid_confirmed' === (string) $invoice->status) {
                return SF_Crypto_Pay_Response::rest(
                    SF_Crypto_Pay_Response::payload(false, 'manual_review', 'Payment verification requires store review. Please reload the payment page.', false, $order, $invoice),
                    409
                );
            }

            if (in_array((string) $order->get_status(), array('cancelled', 'refunded', 'completed', 'trash'), true)) {
                return SF_Crypto_Pay_Response::rest(
                    SF_Crypto_Pay_Response::payload(false, 'order_terminal', 'This order can no longer accept payment.', false, $order, $invoice),
                    409
                );
            }

            return SF_Crypto_Pay_Response::rest(
                SF_Crypto_Pay_Response::payload(
                    true,
                    'workspace_ready',
                    'Crypto payment workspace is ready.',
                    false,
                    $order,
                    $invoice,
                    array(
                        'workspace' => array(
                            'phase' => $invoice ? 'invoice_ready' : 'invoice_required',
                            'asset_code' => 'USDT',
                            'network_code' => 'TRON',
                            'manual_tx_hash_required' => true,
                            'automatic_chain_monitoring' => false,
                        ),
                    )
                ),
                200
            );
        }

        public static function create_invoice($request) {
            $context = self::request_context($request);
            $order = $context['order'];

            $result = class_exists('SF_Crypto_Pay_Invoice_Service')
                ? SF_Crypto_Pay_Invoice_Service::create_or_reuse($order)
                : new WP_Error('invoice_service_unavailable', 'Invoice service is unavailable.');

            if (is_wp_error($result)) {
                return self::error_response($result, $order, null);
            }

            $invoice = $result['invoice'];
            $created = !empty($result['created']);
            return SF_Crypto_Pay_Response::rest(
                SF_Crypto_Pay_Response::payload(
                    true,
                    $created ? 'invoice_created' : 'invoice_reused',
                    $created ? 'Crypto payment invoice created.' : 'Existing crypto payment invoice restored.',
                    false,
                    wc_get_order($order->get_id()),
                    $invoice
                ),
                $created ? 201 : 200
            );
        }

        public static function submit_transaction($request) {
            $context = self::request_context($request);
            $order = $context['order'];
            $invoice_id = sanitize_text_field((string) $request->get_param('invoice_id'));
            $invoice = class_exists('SF_Crypto_Pay_Invoice_Service')
                ? SF_Crypto_Pay_Invoice_Service::get_invoice($invoice_id, $order->get_id())
                : null;
            if (!$invoice) {
                return self::error_response(new WP_Error('invoice_mismatch', 'Crypto invoice does not match this order.'), $order, null, 404);
            }

            $json = $request->get_json_params();
            $tx_hash = is_array($json) && isset($json['tx_hash']) ? (string) $json['tx_hash'] : (string) $request->get_param('tx_hash');
            $result = class_exists('SF_Crypto_Pay_Payment_Service')
                ? SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, $tx_hash)
                : new WP_Error('payment_service_unavailable', 'Payment verification service is unavailable.');

            if (is_wp_error($result)) {
                return self::error_response($result, wc_get_order($order->get_id()), SF_Crypto_Pay_Invoice_Service::get_invoice($invoice_id, $order->get_id()));
            }

            $payload = SF_Crypto_Pay_Response::payload(
                !empty($result['ok']),
                isset($result['code']) ? $result['code'] : 'request_complete',
                isset($result['message']) ? $result['message'] : 'Payment request complete.',
                !empty($result['retryable']),
                isset($result['order']) ? $result['order'] : wc_get_order($order->get_id()),
                isset($result['invoice']) ? $result['invoice'] : SF_Crypto_Pay_Invoice_Service::get_invoice($invoice_id, $order->get_id())
            );
            return SF_Crypto_Pay_Response::rest($payload, isset($result['http_status']) ? (int) $result['http_status'] : 200);
        }

        public static function get_payment_status($request) {
            $context = self::request_context($request);
            $order = wc_get_order($context['order']->get_id());
            $invoice = SF_Crypto_Pay_Invoice_Service::get_current_invoice($order->get_id());

            $confirmed = $order && $order->is_paid();
            if ($confirmed) {
                $code = 'payment_confirmed';
                $message = 'Payment confirmed.';
                $success = true;
                $status = 200;
            } elseif ($invoice && 'paid_confirmed' === (string) $invoice->status) {
                $code = 'manual_review';
                $message = 'Payment verification requires store review. Please reload the payment page.';
                $success = false;
                $status = 409;
            } elseif ($order && in_array((string) $order->get_status(), array('cancelled', 'refunded', 'completed', 'trash'), true)) {
                $code = 'order_terminal';
                $message = 'This order can no longer accept payment.';
                $success = false;
                $status = 409;
            } elseif ($invoice && 'manual_review' === (string) $invoice->status) {
                $code = 'manual_review';
                $message = 'Payment verification requires store review. Please do not submit another transaction.';
                $success = true;
                $status = 200;
            } elseif ($invoice && 'verification_failed' === (string) $invoice->status) {
                $code = 'verification_failed';
                $message = 'The latest transaction could not be verified. You may submit another transaction hash.';
                $success = true;
                $status = 200;
            } else {
                $code = $invoice ? 'payment_waiting' : 'invoice_required';
                $message = $invoice ? 'Payment has not been confirmed yet.' : 'A crypto payment invoice has not been created yet.';
                $success = true;
                $status = 200;
            }

            // No provider call occurs in this route. It is database/order-state only.
            return SF_Crypto_Pay_Response::rest(
                SF_Crypto_Pay_Response::payload($success, $code, $message, false, $order, $invoice),
                $status
            );
        }

        public static function sandbox_success($request) {
            $context = self::request_context($request);
            $order = $context['order'];
            $invoice_id = sanitize_text_field((string) $request->get_param('invoice_id'));
            $invoice = SF_Crypto_Pay_Invoice_Service::get_invoice($invoice_id, $order->get_id());
            if (!$invoice) {
                return self::error_response(new WP_Error('invoice_mismatch', 'Crypto invoice does not match this order.'), $order, null, 404);
            }

            $result = SF_Crypto_Pay_Payment_Service::sandbox_success($order, $invoice);
            if (is_wp_error($result)) {
                return self::error_response($result, wc_get_order($order->get_id()), SF_Crypto_Pay_Invoice_Service::get_invoice($invoice_id, $order->get_id()));
            }

            return SF_Crypto_Pay_Response::rest(
                SF_Crypto_Pay_Response::payload(
                    !empty($result['ok']),
                    isset($result['code']) ? $result['code'] : 'payment_confirmed',
                    isset($result['message']) ? $result['message'] : 'Payment confirmed.',
                    false,
                    isset($result['order']) ? $result['order'] : wc_get_order($order->get_id()),
                    isset($result['invoice']) ? $result['invoice'] : SF_Crypto_Pay_Invoice_Service::get_invoice($invoice_id, $order->get_id()),
                    array('payment' => array('sandbox' => true))
                ),
                isset($result['http_status']) ? (int) $result['http_status'] : 200
            );
        }

        private static function request_context($request) {
            $validated = $request->get_param('_sf_crypto_auth');
            if (is_array($validated) && isset($validated['order']) && $validated['order'] instanceof WC_Order) {
                return $validated;
            }

            return array('order' => null, 'record' => array());
        }

        private static function error_response($error, $order = null, $invoice = null, $status = 0) {
            $data = is_wp_error($error) ? $error->get_error_data() : array();
            if (!$status && is_array($data) && !empty($data['http_status'])) {
                $status = absint($data['http_status']);
            }
            if (!$status) {
                $code = is_wp_error($error) ? sanitize_key($error->get_error_code()) : '';
                $status = self::status_for_error($code);
            }

            return SF_Crypto_Pay_Response::rest(
                SF_Crypto_Pay_Response::from_wp_error($error, $order, $invoice),
                $status
            );
        }

        private static function status_for_error($code) {
            $map = array(
                'sf_crypto_lock_busy' => 409,
                'rate_limited' => 429,
                'sf_crypto_order_paid' => 409,
                'sf_crypto_order_already_paid' => 409,
                'sf_crypto_order_terminal' => 409,
                'manual_review' => 409,
                'invoice_cancelled' => 409,
                'invoice_mismatch' => 404,
                'config_receiver_missing' => 503,
                'config_receiver_invalid' => 503,
                'config_token_contract_missing' => 503,
            );
            return isset($map[$code]) ? $map[$code] : 400;
        }

        private static function permission_error($code, $message, $status) {
            return new WP_Error(
                sanitize_key((string) $code),
                (string) $message,
                array('status' => (int) $status)
            );
        }
    }
}
