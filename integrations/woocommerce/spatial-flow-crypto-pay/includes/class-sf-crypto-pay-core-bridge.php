<?php
/**
 * Compatibility bridge from the WooCommerce integration to Crypto Payment Core.
 *
 * The bridge intentionally contains WordPress-specific HTTP and configuration
 * translation. Platform-neutral chain verification remains inside /core.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('SF_Crypto_Pay_Core_Bridge')) {
    final class SF_Crypto_Pay_Core_Bridge {
        /** @var bool|null */
        private static $core_available = null;

        /** @var string */
        private static $last_backend = 'none';

        
        /**
         * Verify a TRON/USDT payment through the platform-neutral Core.
         *
         * The former V0.3.0 verifier fallback was removed after the M5 real
         * WordPress/WooCommerce compatibility gate passed.
         *
         * @return array
         */
        public static function verify_tron_usdt_payment($tx_hash, $receiver_address, $expected_amount_raw, $invoice_created_at = '') {
            if (!self::bootstrap_core()) {
                self::$last_backend = 'unavailable';
                return array(
                    'ok' => false,
                    'code' => 'verification_unavailable',
                    'message' => 'Payment verification service is unavailable.',
                );
            }

            self::$last_backend = 'core';
            return self::verify_with_core($tx_hash, $receiver_address, $expected_amount_raw, $invoice_created_at);
        }

        /**
         * Human-readable diagnostic value for tests/support tooling.
         *
         * @return string core|unavailable|none
         */
        public static function last_backend() {
            return self::$last_backend;
        }

        /**
         * Return whether the platform-neutral Core can be loaded in this runtime.
         *
         * @return bool
         */
        public static function core_available() {
            return self::bootstrap_core();
        }


        /**
         * Build the platform-neutral verifier for the currently configured
         * TRON/USDT environment. WooCommerce configuration translation stays
         * here; the verifier itself remains in Crypto Payment Core.
         *
         * @param string $chain_code Invoice chain code.
         * @param string $token_code Invoice token code.
         * @return object|null CryptoPaymentCore\Chain\ChainVerifier.
         */
        public static function create_chain_verifier($chain_code, $token_code) {
            if (!self::bootstrap_core()) {
                return null;
            }

            $chain_code = strtoupper(trim((string) $chain_code));
            $token_code = strtoupper(trim((string) $token_code));
            if ('USDT' !== $token_code || 0 !== strpos($chain_code, 'TRON')) {
                return null;
            }

            $settings = get_option('woocommerce_spatial_flow_crypto_settings', array());
            $mode = function_exists('sf_crypto_pay_get_tron_network_mode')
                ? sf_crypto_pay_get_tron_network_mode($settings)
                : 'mainnet';
            $api_base = function_exists('sf_crypto_pay_get_tron_api_base')
                ? sf_crypto_pay_get_tron_api_base($settings, $mode)
                : 'https://api.trongrid.io';
            $api_key = isset($settings['trongrid_api_key']) ? trim((string) $settings['trongrid_api_key']) : '';
            $contract = function_exists('sf_crypto_pay_get_usdt_contract_hex')
                ? sf_crypto_pay_get_usdt_contract_hex($settings, $mode)
                : '';

            if (!$contract) {
                return null;
            }

            self::$last_backend = 'core';
            return new \CryptoPaymentCore\Tron\TronGridUsdtVerifier(
                self::create_wordpress_http_client(),
                new \CryptoPaymentCore\Tron\TronNetworkConfig($api_base, $contract, $api_key)
            );
        }

        
        /**
         * Classify a verifier result using the Core payment policy.
         *
         * @return string confirmed|retryable|rejected|manual_review
         */
        public static function verification_disposition($verification) {
            if (!self::bootstrap_core()
                || !class_exists('CryptoPaymentCore\\Payment\\VerificationPolicy')
                || !class_exists('CryptoPaymentCore\\Payment\\VerificationDisposition')) {
                return 'manual_review';
            }

            $result = \CryptoPaymentCore\Chain\VerificationResult::fromArray((array) $verification);
            return \CryptoPaymentCore\Payment\VerificationPolicy::classify($result);
        }

                /**
         * Load either the bundled Core (release package) or repository Core
         * (development checkout). Core currently requires PHP 8.1+.
         *
         * @return bool
         */
        private static function bootstrap_core() {
            if (self::$core_available !== null) {
                return self::$core_available;
            }

            if (PHP_VERSION_ID < 80100) {
                self::$core_available = false;
                return false;
            }

            $plugin_root = dirname(__DIR__);
            $repo_root = dirname(__DIR__, 4);
            $candidates = array(
                $plugin_root . '/vendor/crypto-payment-core/autoload.php',
                $repo_root . '/core/autoload.php',
            );

            foreach ($candidates as $autoload) {
                if (is_readable($autoload)) {
                    require_once $autoload;
                    break;
                }
            }

            self::$core_available = class_exists('CryptoPaymentCore\\Tron\\TronGridUsdtVerifier')
                && class_exists('CryptoPaymentCore\\Tron\\TronNetworkConfig')
                && class_exists('CryptoPaymentCore\\Chain\\VerificationRequest')
                && interface_exists('CryptoPaymentCore\\Contracts\\HttpClient');

            return self::$core_available;
        }

        /**
         * @return array
         */
        private static function verify_with_core($tx_hash, $receiver_address, $expected_amount_raw, $invoice_created_at) {
            $settings = get_option('woocommerce_spatial_flow_crypto_settings', array());
            $mode = function_exists('sf_crypto_pay_get_tron_network_mode')
                ? sf_crypto_pay_get_tron_network_mode($settings)
                : 'mainnet';
            $api_base = function_exists('sf_crypto_pay_get_tron_api_base')
                ? sf_crypto_pay_get_tron_api_base($settings, $mode)
                : 'https://api.trongrid.io';
            $api_key = isset($settings['trongrid_api_key']) ? trim((string) $settings['trongrid_api_key']) : '';
            $contract = function_exists('sf_crypto_pay_get_usdt_contract_hex')
                ? sf_crypto_pay_get_usdt_contract_hex($settings, $mode)
                : '';

            if (!$contract) {
                return array(
                    'ok' => false,
                    'code' => 'config_token_contract_missing',
                    'message' => 'The USDT contract address for the selected TRON network is not configured. Please contact store support.',
                );
            }

            $invoice_created_at_utc = $invoice_created_at;
            if ($invoice_created_at !== '' && function_exists('get_gmt_from_date')) {
                $invoice_created_at_utc = get_gmt_from_date($invoice_created_at);
            }

            try {
                $verifier = self::create_chain_verifier(
                    function_exists('sf_crypto_pay_get_tron_chain_code') ? sf_crypto_pay_get_tron_chain_code($mode) : 'TRON',
                    'USDT'
                );
                if (!$verifier) {
                    throw new \RuntimeException('Core verifier is unavailable for the configured asset.');
                }
                $request = new \CryptoPaymentCore\Chain\VerificationRequest(
                    (string) $tx_hash,
                    (string) $receiver_address,
                    (string) $expected_amount_raw,
                    $invoice_created_at_utc !== '' ? (string) $invoice_created_at_utc : null
                );

                return $verifier->verify($request)->toArray();
            } catch (\Throwable $e) {
                return array(
                    'ok' => false,
                    'code' => 'core_verifier_error',
                    'message' => 'Payment verification requires store review.',
                );
            }
        }

        /**
         * Create the WordPress implementation of the Core HTTP port lazily.
         *
         * @return \CryptoPaymentCore\Contracts\HttpClient
         */
        private static function create_wordpress_http_client() {
            return new class implements \CryptoPaymentCore\Contracts\HttpClient {
                public function get(string $url, array $headers = array(), int $timeoutSeconds = 20): \CryptoPaymentCore\Http\HttpResponse {
                    $response = wp_remote_get($url, array(
                        'timeout' => $timeoutSeconds,
                        'headers' => $headers,
                    ));

                    if (is_wp_error($response)) {
                        throw new \CryptoPaymentCore\Http\HttpClientException($response->get_error_message());
                    }

                    return new \CryptoPaymentCore\Http\HttpResponse(
                        (int) wp_remote_retrieve_response_code($response),
                        (string) wp_remote_retrieve_body($response)
                    );
                }

                public function postJson(string $url, array $payload, array $headers = array(), int $timeoutSeconds = 20): \CryptoPaymentCore\Http\HttpResponse {
                    $response = wp_remote_post($url, array(
                        'timeout' => $timeoutSeconds,
                        'headers' => $headers,
                        'body' => wp_json_encode($payload),
                    ));

                    if (is_wp_error($response)) {
                        throw new \CryptoPaymentCore\Http\HttpClientException($response->get_error_message());
                    }

                    return new \CryptoPaymentCore\Http\HttpResponse(
                        (int) wp_remote_retrieve_response_code($response),
                        (string) wp_remote_retrieve_body($response)
                    );
                }
            };
        }
    }
}
