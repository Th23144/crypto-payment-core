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
         * Verify a TRON/USDT payment through the platform-neutral Core when it
         * is available. The legacy verifier remains an explicit rollback path
         * during migration and for PHP runtimes older than the Core baseline.
         *
         * @param string $tx_hash Transaction hash.
         * @param string $receiver_address Expected receiver.
         * @param string $expected_amount_raw Expected token amount in raw units.
         * @param string $invoice_created_at Invoice creation time in WP local time.
         * @return array
         */
        public static function verify_tron_usdt_payment($tx_hash, $receiver_address, $expected_amount_raw, $invoice_created_at = '') {
            if (!self::force_legacy() && self::bootstrap_core()) {
                self::$last_backend = 'core';
                return self::verify_with_core($tx_hash, $receiver_address, $expected_amount_raw, $invoice_created_at);
            }

            self::$last_backend = 'legacy';
            if (function_exists('sf_crypto_pay_verify_tron_usdt_payment')) {
                return sf_crypto_pay_verify_tron_usdt_payment(
                    $tx_hash,
                    $receiver_address,
                    $expected_amount_raw,
                    $invoice_created_at
                );
            }

            return array(
                'ok' => false,
                'code' => 'verification_unavailable',
                'message' => 'Payment verification service is unavailable.',
            );
        }

        /**
         * Human-readable diagnostic value for tests/support tooling.
         *
         * @return string core|legacy|none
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
            if (self::force_legacy() || !self::bootstrap_core()) {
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
         * Classify a verifier result using Core payment policy when available.
         * The compatibility fallback mirrors the V0.3.0 behavior exactly.
         *
         * @param array $verification Verifier result.
         * @return string confirmed|retryable|rejected|manual_review
         */
        public static function verification_disposition($verification) {
            if (self::bootstrap_core()
                && class_exists('CryptoPaymentCore\\Payment\\VerificationPolicy')
                && class_exists('CryptoPaymentCore\\Payment\\VerificationDisposition')) {
                $result = \CryptoPaymentCore\Chain\VerificationResult::fromArray((array) $verification);
                return \CryptoPaymentCore\Payment\VerificationPolicy::classify($result);
            }

            if (!empty($verification['ok'])) {
                return 'confirmed';
            }

            $code = !empty($verification['code']) ? strtolower((string) $verification['code']) : '';
            $retryable = array(
                'tron_api_error',
                'tron_api_invalid_response',
                'not_found_or_unconfirmed',
                'tx_not_found_or_unconfirmed',
                'verification_unavailable',
            );
            if (in_array($code, $retryable, true)) {
                return 'retryable';
            }

            $rejected = array(
                'receiver_mismatch',
                'old_transaction',
                'wrong_token',
                'amount_too_low',
                'no_transfer_event',
                'tx_found_no_transfer_event',
                'tx_found_no_token_logs',
                'transaction_failed',
                'not_matched',
            );
            if (in_array($code, $rejected, true)) {
                return 'rejected';
            }

            return 'manual_review';
        }

        /**
         * @return bool
         */
        private static function force_legacy() {
            return defined('SF_CRYPTO_PAY_FORCE_LEGACY_VERIFIER')
                && SF_CRYPTO_PAY_FORCE_LEGACY_VERIFIER;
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
         * Create the WordPress implementation of the Core HTTP port lazily so
         * PHP 7.4 can still parse/load the WooCommerce integration and fall back
         * to the legacy verifier without loading PHP-8.1-only Core files.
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
