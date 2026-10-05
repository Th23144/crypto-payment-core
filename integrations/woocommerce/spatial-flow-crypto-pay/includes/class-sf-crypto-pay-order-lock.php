<?php
/**
 * Order-scoped payment lock for Crypto Workspace writes.
 *
 * MySQL/MariaDB uses GET_LOCK()/RELEASE_LOCK(). Database layers that do not
 * implement named advisory locks (for example WordPress Playground's SQLite
 * driver) fall back to an atomic WordPress option lock. Locks are re-entrant
 * within the same PHP request so adapter/Core composition cannot self-deadlock.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('SF_Crypto_Pay_Order_Lock')) {
    final class SF_Crypto_Pay_Order_Lock {
        const DEFAULT_TIMEOUT = 5;
        const FALLBACK_TTL = 30;

        /** @var array<string,array{backend:string,depth:int,token:string,option:string}> */
        private static $held = array();

        public static function key($order_id) {
            $scope = get_current_blog_id() . ':' . absint($order_id);
            return 'sfcp:' . sha1($scope);
        }

        public static function acquire($order_id, $timeout = self::DEFAULT_TIMEOUT) {
            global $wpdb;

            $order_id = absint($order_id);
            if (!$order_id) {
                return new WP_Error('sf_crypto_lock_invalid_order', 'Invalid order lock scope.');
            }

            $key = self::key($order_id);
            if (isset(self::$held[$key])) {
                self::$held[$key]['depth']++;
                return true;
            }

            $timeout = max(0, absint($timeout));
            $result = $wpdb->get_var(
                $wpdb->prepare('SELECT GET_LOCK(%s, %d)', $key, $timeout)
            );

            if ('1' === (string) $result) {
                self::$held[$key] = array(
                    'backend' => 'mysql',
                    'depth' => 1,
                    'token' => '',
                    'option' => '',
                );
                return true;
            }

            // A supported advisory-lock backend returns 0 when it timed out.
            // Only null/false/unsupported results may use the portable fallback.
            if ('0' === (string) $result) {
                return self::busy_error();
            }

            return self::acquire_option_lock($key, $timeout);
        }

        public static function release($order_id) {
            global $wpdb;

            $order_id = absint($order_id);
            if (!$order_id) {
                return;
            }

            $key = self::key($order_id);
            if (!isset(self::$held[$key])) {
                return;
            }

            if (self::$held[$key]['depth'] > 1) {
                self::$held[$key]['depth']--;
                return;
            }

            $held = self::$held[$key];
            unset(self::$held[$key]);

            if ('mysql' === $held['backend']) {
                $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $key));
                return;
            }

            if ('option' === $held['backend']) {
                self::delete_option_lock_if_owned($held['option'], $held['token']);
            }
        }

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

        private static function acquire_option_lock($key, $timeout) {
            if (!function_exists('add_option') || !function_exists('get_option')) {
                return self::busy_error();
            }

            $option = '_sfcp_lock_' . sha1($key);
            try {
                $token = bin2hex(random_bytes(16));
            } catch (\Throwable $e) {
                $token = sha1(uniqid($key, true) . mt_rand());
            }

            $deadline = microtime(true) + max(0, (int) $timeout);
            do {
                $expires = time() + self::FALLBACK_TTL;
                $value = wp_json_encode(array('token' => $token, 'expires' => $expires));
                if (add_option($option, $value, '', false)) {
                    self::$held[$key] = array(
                        'backend' => 'option',
                        'depth' => 1,
                        'token' => $token,
                        'option' => $option,
                    );
                    return true;
                }

                $existing = get_option($option, '');
                $decoded = is_string($existing) ? json_decode($existing, true) : null;
                if (is_array($decoded) && !empty($decoded['expires']) && (int) $decoded['expires'] < time()) {
                    self::delete_option_value_if_equal($option, (string) $existing);
                    continue;
                }

                if (microtime(true) >= $deadline) {
                    break;
                }
                usleep(50000);
            } while (true);

            return self::busy_error();
        }

        private static function delete_option_lock_if_owned($option, $token) {
            if (!function_exists('get_option')) {
                return;
            }
            $existing = get_option($option, '');
            $decoded = is_string($existing) ? json_decode($existing, true) : null;
            if (!is_array($decoded) || empty($decoded['token']) || !hash_equals((string) $decoded['token'], (string) $token)) {
                return;
            }
            self::delete_option_value_if_equal($option, (string) $existing);
        }

        private static function delete_option_value_if_equal($option, $expected) {
            global $wpdb;

            if (isset($wpdb->options) && method_exists($wpdb, 'delete')) {
                $wpdb->delete(
                    $wpdb->options,
                    array('option_name' => $option, 'option_value' => $expected),
                    array('%s', '%s')
                );
                if (function_exists('wp_cache_delete')) {
                    wp_cache_delete($option, 'options');
                }
                return;
            }

            // Minimal compatibility path for nonstandard DB shims/test harnesses.
            if (function_exists('get_option') && function_exists('delete_option') && hash_equals((string) get_option($option, ''), $expected)) {
                delete_option($option);
            }
        }

        private static function busy_error() {
            return new WP_Error(
                'sf_crypto_lock_busy',
                'This payment operation is already being processed.',
                array('retryable' => true)
            );
        }
    }
}
