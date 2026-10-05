<?php
/**
 * Project 2 order-authorization boundary.
 *
 * Owns the first-phase eligibility rules for future Crypto Workspace
 * operations. It also provides the gateway-scoped WooCommerce payable-status
 * filter required for on-hold Crypto order recovery.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('SF_Crypto_Pay_Order_Guard')) {
    final class SF_Crypto_Pay_Order_Guard {
        const GATEWAY_ID = 'spatial_flow_crypto';

        /**
         * First-phase unpaid statuses accepted by future Workspace operations.
         *
         * @return array
         */
        public static function get_allowed_unpaid_statuses() {
            return array('on-hold', 'pending');
        }

        /**
         * Return whether the Project 2 Workspace feature flag is enabled.
         *
         * @return bool
         */
        public static function is_workspace_enabled() {
            $settings = get_option('woocommerce_spatial_flow_crypto_settings', array());
            return isset($settings[SF_CRYPTO_PAY_WORKSPACE_FLAG_FIELD])
                && 'yes' === $settings[SF_CRYPTO_PAY_WORKSPACE_FLAG_FIELD];
        }

        /**
         * Return whether an object is a WooCommerce order for this gateway.
         *
         * @param mixed $order Candidate order.
         * @return bool
         */
        public static function is_crypto_order($order) {
            return class_exists('WC_Order')
                && $order instanceof WC_Order
                && self::GATEWAY_ID === $order->get_payment_method();
        }

        /**
         * Validate a future Workspace operation against the locked Step 2A
         * order/gateway/status rules.
         *
         * @param mixed $order Candidate order.
         * @param bool  $require_workspace_enabled Whether the feature flag must be enabled.
         * @return true|WP_Error
         */
        public static function validate_workspace_order($order, $require_workspace_enabled = true) {
            if (!class_exists('WC_Order') || !($order instanceof WC_Order)) {
                return new WP_Error('sf_crypto_invalid_order', 'Invalid WooCommerce order.');
            }

            if (self::GATEWAY_ID !== $order->get_payment_method()) {
                return new WP_Error('sf_crypto_wrong_gateway', 'Order does not use the Spatial Flow Crypto gateway.');
            }

            if ($require_workspace_enabled && !self::is_workspace_enabled()) {
                return new WP_Error('sf_crypto_workspace_disabled', 'Project 2 Crypto Workspace is disabled.');
            }

            if ($order->is_paid()) {
                return new WP_Error('sf_crypto_order_paid', 'Order is already paid.');
            }

            $status = (string) $order->get_status();
            if (in_array($status, array('cancelled', 'refunded', 'completed', 'trash'), true)) {
                return new WP_Error('sf_crypto_order_terminal', 'Order is not eligible for Workspace payment operations.');
            }

            if (!in_array($status, self::get_allowed_unpaid_statuses(), true)) {
                return new WP_Error('sf_crypto_order_status_not_allowed', 'Order status is not eligible for Workspace payment operations.');
            }

            return true;
        }

        /**
         * WooCommerce filter signature:
         * woocommerce_valid_order_statuses_for_payment( array $statuses, WC_Order $order )
         * Priority: 10. Accepted arguments: 2.
         *
         * The filter remains fully gateway-scoped. It only adds on-hold while
         * the Project 2 flag is enabled and the current order itself is an
         * unpaid on-hold spatial_flow_crypto order. Existing WooCommerce
         * statuses are preserved unchanged.
         *
         * @param array $statuses Existing valid payment statuses.
         * @param mixed $order WooCommerce order.
         * @return array
         */
        public static function filter_valid_order_statuses_for_payment($statuses, $order) {
            if (!is_array($statuses)) {
                $statuses = array();
            }

            if (!self::is_workspace_enabled() || !self::is_crypto_order($order)) {
                return $statuses;
            }

            if ($order->is_paid() || 'on-hold' !== (string) $order->get_status()) {
                return $statuses;
            }

            if (!in_array('on-hold', $statuses, true)) {
                $statuses[] = 'on-hold';
            }

            return array_values(array_unique($statuses));
        }
    }
}
