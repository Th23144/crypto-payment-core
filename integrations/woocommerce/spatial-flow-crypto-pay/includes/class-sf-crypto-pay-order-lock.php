<?php
/**
 * Order-scoped MySQL advisory lock family for Crypto Workspace writes.
 *
 * The same order lock serializes invoice create/reuse, rate-limit reservation,
 * verification state writes, and final settlement. TronGrid HTTP requests are
 * intentionally performed outside this lock and settlement re-enters the lock
 * only after a verification result is available.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('SF_Crypto_Pay_Order_Lock')) {
    final class SF_Crypto_Pay_Order_Lock {
        const DEFAULT_TIMEOUT = 5;

        /**
         * Build a deterministic MySQL named-lock key under the common family.
         *
         * @param int $order_id WooCommerce order ID.
         * @return string
         */
        public static function key($order_id) {
            $scope = get_current_blog_id() . ':' . absint($order_id);
            return 'sfcp:' . sha1($scope);
        }

        /**
         * Acquire the order-scoped advisory lock.
         *
         * @param int $order_id WooCommerce order ID.
         * @param int $timeout Seconds to wait.
         * @return true|WP_Error
         */
        public static function acquire($order_id, $timeout = self::DEFAULT_TIMEOUT) {
            global $wpdb;

            $order_id = absint($order_id);
            if (!$order_id) {
                return new WP_Error('sf_crypto_lock_invalid_order', 'Invalid order lock scope.');
            }

            $timeout = max(0, absint($timeout));
            $result = $wpdb->get_var(
                $wpdb->prepare('SELECT GET_LOCK(%s, %d)', self::key($order_id), $timeout)
            );

            if ('1' !== (string) $result) {
                return new WP_Error(
                    'sf_crypto_lock_busy',
                    'This payment operation is already being processed.',
                    array('retryable' => true)
                );
            }

            return true;
        }

        /**
         * Release the order-scoped advisory lock.
         *
         * @param int $order_id WooCommerce order ID.
         * @return void
         */
        public static function release($order_id) {
            global $wpdb;

            $order_id = absint($order_id);
            if (!$order_id) {
                return;
            }

            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::key($order_id)));
        }

        /**
         * Execute a callback while holding the order-scoped advisory lock.
         *
         * @param int      $order_id WooCommerce order ID.
         * @param callable $callback Callback executed after the lock is acquired.
         * @param int      $timeout Seconds to wait.
         * @return mixed|WP_Error
         */
        public static function with_lock($order_id, $callback, $timeout = self::DEFAULT_TIMEOUT) {
            $acquired = self::acquire($order_id, $timeout);
            if (is_wp_error($acquired)) {
                return $acquired;
            }

            try {
                return call_user_func($callback);
            } finally {
                self::release($order_id);
            }
        }
    }
}
