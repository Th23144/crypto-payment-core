<?php
/**
 * Project 2 Workspace authorization-token implementation.
 *
 * Locked first-phase contract: scheme B.
 * - short-lived signed opaque token
 * - issued only from a server-verified WooCommerce order-pay context
 * - sent later through X-SF-Workspace-Token
 * - no raw WooCommerce Order Key in token, transient record, normal JSON,
 *   logs, or order notes
 * - no HttpOnly Workspace Cookie implementation in the first phase
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('SF_Crypto_Pay_Workspace_Token')) {
    final class SF_Crypto_Pay_Workspace_Token {
        const VERSION = 1;
        const TOKEN_LIFETIME = 1800;
        const TOKEN_PREFIX = 'v1';
        const TRANSIENT_PREFIX = 'sfcp_ws_';
        const GATEWAY_ID = 'spatial_flow_crypto';

        /**
         * Return the current feature epoch without resetting an existing value.
         *
         * @return int
         */
        public static function get_feature_epoch() {
            $stored = get_option(SF_CRYPTO_PAY_WORKSPACE_EPOCH_OPTION, null);
            if (null === $stored || false === $stored || '' === $stored) {
                add_option(SF_CRYPTO_PAY_WORKSPACE_EPOCH_OPTION, 1, '', false);
                return 1;
            }

            return max(1, absint($stored));
        }

        /**
         * Increment the feature epoch monotonically after a real flag change.
         *
         * @return int
         */
        public static function increment_feature_epoch() {
            $next = self::get_feature_epoch() + 1;
            update_option(SF_CRYPTO_PAY_WORKSPACE_EPOCH_OPTION, $next, false);
            return $next;
        }

        /**
         * Build a non-reversible, server-secret-bound Order Key digest.
         * Raw Order Keys are never stored by this class.
         *
         * @param string $order_key Raw WooCommerce Order Key available only in-memory.
         * @return string
         */
        public static function digest_order_key($order_key) {
            $order_key = (string) $order_key;
            $key = self::derive_hmac_key('sf-crypto-order-key-digest-v1');
            return hash_hmac('sha256', $order_key, $key);
        }

        /**
         * Issue a browser-facing opaque Workspace Token from the in-request
         * verified order-pay context prepared by SF_Crypto_Pay_Workspace.
         *
         * No public endpoint is registered in Step 2A.
         *
         * @param string $auth_context guest, customer, or manager.
         * @return array|WP_Error
         */
        public static function issue_from_verified_context($auth_context) {
            if (!class_exists('SF_Crypto_Pay_Workspace')) {
                return new WP_Error('sf_crypto_workspace_context_unavailable', 'Verified Workspace context is unavailable.');
            }

            $context = SF_Crypto_Pay_Workspace::get_verified_order_pay_context();
            if (!is_array($context) || empty($context['order_id']) || empty($context['order_key_digest'])) {
                return new WP_Error('sf_crypto_workspace_context_missing', 'Verified Workspace context is required before token issuance.');
            }

            $order = function_exists('wc_get_order') ? wc_get_order(absint($context['order_id'])) : false;
            $eligible = class_exists('SF_Crypto_Pay_Order_Guard')
                ? SF_Crypto_Pay_Order_Guard::validate_workspace_order($order, true)
                : new WP_Error('sf_crypto_order_guard_unavailable', 'Order guard is unavailable.');

            if (is_wp_error($eligible)) {
                return $eligible;
            }

            $auth_context = sanitize_key($auth_context);
            $actor = self::resolve_actor_binding($order, $auth_context);
            if (is_wp_error($actor)) {
                return $actor;
            }

            try {
                $identifier_bytes = random_bytes(32);
            } catch (Exception $e) {
                return new WP_Error('sf_crypto_token_entropy_failed', 'Unable to create a secure Workspace token.');
            }

            $identifier = self::base64url_encode($identifier_bytes);
            $signed_value = self::TOKEN_PREFIX . '.' . $identifier;
            $tag = self::base64url_encode(hash_hmac('sha256', $signed_value, self::signing_key(), true));
            $token = $signed_value . '.' . $tag;

            $issued_at = time();
            $expires_at = $issued_at + self::TOKEN_LIFETIME;
            $jti = hash('sha256', $identifier);
            $record = array(
                'version' => self::VERSION,
                'jti' => $jti,
                'blog_id' => get_current_blog_id(),
                'order_id' => (int) $order->get_id(),
                'gateway_id' => self::GATEWAY_ID,
                'order_key_digest' => (string) $context['order_key_digest'],
                'order_customer_id' => (int) $order->get_customer_id(),
                'actor_user_id' => (int) $actor['actor_user_id'],
                'auth_context' => (string) $actor['auth_context'],
                'issued_at' => $issued_at,
                'expires_at' => $expires_at,
                'feature_epoch' => self::get_feature_epoch(),
            );

            set_transient(self::transient_key($jti), $record, self::TOKEN_LIFETIME);

            return array(
                'token' => $token,
                'expires_at' => $expires_at,
                'auth_context' => $record['auth_context'],
            );
        }

        /**
         * Validate a Workspace Token against its server-side record and the
         * current authoritative WooCommerce order state.
         *
         * @param string $token Browser-provided X-SF-Workspace-Token value.
         * @param int    $expected_order_id Optional route/order binding.
         * @param bool   $allow_terminal_read Allow a still-valid token to read terminal order state.
         * @return array|WP_Error
         */
        public static function validate($token, $expected_order_id = 0, $allow_terminal_read = false) {
            $parsed = self::parse_and_authenticate_token($token);
            if (is_wp_error($parsed)) {
                return $parsed;
            }

            $jti = hash('sha256', $parsed['identifier']);
            $record = get_transient(self::transient_key($jti));
            if (!is_array($record)) {
                return new WP_Error('sf_crypto_token_record_missing', 'Workspace token is missing or expired.');
            }

            if (!isset($record['version'], $record['jti'], $record['blog_id'], $record['order_id'], $record['gateway_id'], $record['order_key_digest'], $record['order_customer_id'], $record['actor_user_id'], $record['auth_context'], $record['issued_at'], $record['expires_at'], $record['feature_epoch'])) {
                return new WP_Error('sf_crypto_token_record_invalid', 'Workspace token record is invalid.');
            }

            if (!hash_equals((string) $record['jti'], $jti)) {
                return new WP_Error('sf_crypto_token_jti_mismatch', 'Workspace token identifier does not match its server record.');
            }

            if (self::VERSION !== (int) $record['version']) {
                return new WP_Error('sf_crypto_token_version_mismatch', 'Workspace token version is not supported.');
            }

            if ((int) $record['expires_at'] < time()) {
                delete_transient(self::transient_key($jti));
                return new WP_Error('sf_crypto_token_expired', 'Workspace token has expired.');
            }

            if ((int) $record['blog_id'] !== (int) get_current_blog_id()) {
                return new WP_Error('sf_crypto_token_blog_mismatch', 'Workspace token is not valid for this site.');
            }

            if (self::GATEWAY_ID !== (string) $record['gateway_id']) {
                return new WP_Error('sf_crypto_token_gateway_mismatch', 'Workspace token is not valid for this gateway.');
            }

            if ($expected_order_id && (int) $record['order_id'] !== absint($expected_order_id)) {
                return new WP_Error('sf_crypto_token_order_mismatch', 'Workspace token is not valid for this order.');
            }

            if (!class_exists('SF_Crypto_Pay_Order_Guard') || !SF_Crypto_Pay_Order_Guard::is_workspace_enabled()) {
                return new WP_Error('sf_crypto_workspace_disabled', 'Project 2 Crypto Workspace is disabled.');
            }

            if ((int) $record['feature_epoch'] !== self::get_feature_epoch()) {
                return new WP_Error('sf_crypto_token_epoch_mismatch', 'Workspace token is no longer valid.');
            }

            $order = function_exists('wc_get_order') ? wc_get_order((int) $record['order_id']) : false;
            if (!class_exists('SF_Crypto_Pay_Order_Guard') || !SF_Crypto_Pay_Order_Guard::is_crypto_order($order)) {
                return new WP_Error('sf_crypto_wrong_gateway', 'Workspace token is not valid for this order.');
            }

            if (!$allow_terminal_read) {
                $eligible = SF_Crypto_Pay_Order_Guard::validate_workspace_order($order, true);
                if (is_wp_error($eligible)) {
                    return $eligible;
                }
            }

            if ((int) $record['order_customer_id'] !== (int) $order->get_customer_id()) {
                return new WP_Error('sf_crypto_token_customer_binding_mismatch', 'Workspace token customer binding is no longer valid.');
            }

            $current_order_key_digest = self::digest_order_key($order->get_order_key());
            if (!hash_equals((string) $record['order_key_digest'], $current_order_key_digest)) {
                return new WP_Error('sf_crypto_token_order_key_mismatch', 'Workspace token order binding is no longer valid.');
            }

            $actor_valid = self::validate_actor_binding($record, $order);
            if (is_wp_error($actor_valid)) {
                return $actor_valid;
            }

            return array(
                'record' => $record,
                'order' => $order,
            );
        }

        /**
         * Resolve the actor binding at issuance time.
         *
         * @param WC_Order $order WooCommerce order.
         * @param string   $auth_context Requested actor context.
         * @return array|WP_Error
         */
        private static function resolve_actor_binding($order, $auth_context) {
            $current_user_id = get_current_user_id();
            $order_customer_id = (int) $order->get_customer_id();

            if ('manager' === $auth_context) {
                if (!$current_user_id || !current_user_can('manage_woocommerce')) {
                    return new WP_Error('sf_crypto_manager_required', 'WooCommerce manager permission is required.');
                }
                return array('actor_user_id' => $current_user_id, 'auth_context' => 'manager');
            }

            if ('customer' === $auth_context) {
                if (!$current_user_id || !$order_customer_id || $current_user_id !== $order_customer_id) {
                    return new WP_Error('sf_crypto_customer_binding_invalid', 'Logged-in customer does not match the order customer.');
                }
                return array('actor_user_id' => $current_user_id, 'auth_context' => 'customer');
            }

            if ('guest' === $auth_context) {
                if ($current_user_id || 0 !== $order_customer_id) {
                    return new WP_Error('sf_crypto_guest_binding_invalid', 'Guest Workspace token cannot be issued for this order actor.');
                }
                return array('actor_user_id' => 0, 'auth_context' => 'guest');
            }

            return new WP_Error('sf_crypto_auth_context_invalid', 'Workspace actor context is invalid.');
        }

        /**
         * Re-check the actor binding against the current request user.
         *
         * @param array    $record Server-side token record.
         * @param WC_Order $order WooCommerce order.
         * @return true|WP_Error
         */
        private static function validate_actor_binding($record, $order) {
            $current_user_id = get_current_user_id();
            $auth_context = (string) $record['auth_context'];
            $actor_user_id = (int) $record['actor_user_id'];
            $order_customer_id = (int) $order->get_customer_id();

            if ('manager' === $auth_context) {
                if (!$current_user_id || $current_user_id !== $actor_user_id || !current_user_can('manage_woocommerce')) {
                    return new WP_Error('sf_crypto_token_actor_mismatch', 'Workspace token manager binding is invalid.');
                }
                return true;
            }

            if ('customer' === $auth_context) {
                if (!$current_user_id || $current_user_id !== $actor_user_id || $current_user_id !== $order_customer_id) {
                    return new WP_Error('sf_crypto_token_actor_mismatch', 'Workspace token customer binding is invalid.');
                }
                return true;
            }

            if ('guest' === $auth_context) {
                if (0 !== $current_user_id || 0 !== $actor_user_id || 0 !== $order_customer_id) {
                    return new WP_Error('sf_crypto_token_actor_mismatch', 'Workspace token guest binding is invalid.');
                }
                return true;
            }

            return new WP_Error('sf_crypto_token_actor_mismatch', 'Workspace token actor binding is invalid.');
        }

        /**
         * Parse and authenticate the opaque browser token.
         *
         * @param string $token Token value.
         * @return array|WP_Error
         */
        private static function parse_and_authenticate_token($token) {
            $token = is_string($token) ? trim($token) : '';
            if (!preg_match('/^v1\.([A-Za-z0-9_-]{43})\.([A-Za-z0-9_-]{43})$/', $token, $matches)) {
                return new WP_Error('sf_crypto_token_malformed', 'Workspace token is malformed.');
            }

            $identifier = $matches[1];
            $provided_tag = $matches[2];
            $signed_value = self::TOKEN_PREFIX . '.' . $identifier;
            $expected_tag = self::base64url_encode(hash_hmac('sha256', $signed_value, self::signing_key(), true));

            if (!hash_equals($expected_tag, $provided_tag)) {
                return new WP_Error('sf_crypto_token_bad_hmac', 'Workspace token authentication failed.');
            }

            return array('identifier' => $identifier);
        }

        /**
         * Derive a plugin-context-specific HMAC key from WordPress auth salt.
         *
         * @param string $context Key-derivation context.
         * @return string Binary key.
         */
        private static function derive_hmac_key($context) {
            return hash_hmac('sha256', (string) $context, wp_salt('auth'), true);
        }

        /**
         * Return the token-signing key.
         *
         * @return string Binary key.
         */
        private static function signing_key() {
            return self::derive_hmac_key('sf-crypto-workspace-token-signing-v1');
        }

        /**
         * Build the transient key from the one-way token identifier digest.
         *
         * @param string $jti One-way token identifier digest.
         * @return string
         */
        private static function transient_key($jti) {
            return self::TRANSIENT_PREFIX . (string) $jti;
        }

        /**
         * RFC 4648 URL-safe base64 without padding.
         *
         * @param string $binary Binary input.
         * @return string
         */
        private static function base64url_encode($binary) {
            return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
        }
    }
}
