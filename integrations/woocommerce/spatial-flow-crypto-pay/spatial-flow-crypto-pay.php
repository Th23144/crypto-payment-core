<?php
/**
 * Plugin Name: Spatial Flow Crypto Pay Trial
 * Description: Trial WooCommerce crypto payment gateway for USDT on TRON/TRC20. Creates a b.ai-style payment page and lets customers submit a transaction hash for automatic TRON transaction-hash verification. No private keys, no wallet connection, no third-party gateway.
 * Version: 0.3.0
 * Requires PHP: 8.1
 * Author: Spatial Flow
 * Text Domain: sf-crypto-pay
 */

if (!defined('ABSPATH')) {
    exit;
}

define('SF_CRYPTO_PAY_VERSION', '0.3.0');
define('SF_CRYPTO_PAY_FILE', __FILE__);
define('SF_CRYPTO_PAY_DIR', plugin_dir_path(__FILE__));
define('SF_CRYPTO_PAY_URL', plugin_dir_url(__FILE__));
define('SF_CRYPTO_PAY_WORKSPACE_FLAG_FIELD', 'project2_workspace_enabled');
define('SF_CRYPTO_PAY_WORKSPACE_EPOCH_OPTION', 'sf_crypto_workspace_token_epoch');

/**
 * Load the Project 2 integration modules.
 *
 * Version 0.3.0 adds the Project 2 BIG BATCH B customer-facing Step-03 Crypto
 * Workspace presentation on top of the accepted V0.2.9 backend. Backend service,
 * authorization, REST, compatibility persistence and Woo presentation remain
 * stable while real-chain verification/settlement is Core-owned. QR, expiry/countdown, automatic monitoring, multi-asset/network
 * selection and Step 04 remain outside this plugin release.
 */
$sf_crypto_pay_class_files = array(
    'includes/class-sf-crypto-pay-core-bridge.php',
    'includes/class-sf-crypto-pay-domain-mapper.php',
    'includes/class-sf-crypto-pay-core-application.php',
    'includes/class-sf-crypto-pay-order-guard.php',
    'includes/class-sf-crypto-pay-order-lock.php',
    'includes/class-sf-crypto-pay-workspace-token.php',
    'includes/class-sf-crypto-pay-invoice-service.php',
    'includes/class-sf-crypto-pay-payment-service.php',
    'includes/class-sf-crypto-pay-rest-controller.php',
    'includes/class-sf-crypto-pay-workspace.php',
    'includes/class-sf-crypto-pay-response.php',
);

foreach ($sf_crypto_pay_class_files as $sf_crypto_pay_class_file) {
    $sf_crypto_pay_class_path = SF_CRYPTO_PAY_DIR . $sf_crypto_pay_class_file;
    if (is_readable($sf_crypto_pay_class_path)) {
        require_once $sf_crypto_pay_class_path;
    }
}

unset($sf_crypto_pay_class_file, $sf_crypto_pay_class_files, $sf_crypto_pay_class_path);

register_activation_hook(__FILE__, 'sf_crypto_pay_activate');
function sf_crypto_pay_activate() {
    global $wpdb;
    $charset_collate = $wpdb->get_charset_collate();
    $invoices = $wpdb->prefix . 'sf_crypto_invoices';
    $logs = $wpdb->prefix . 'sf_crypto_logs';
    $transactions = $wpdb->prefix . 'sf_crypto_transactions';

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    $sql1 = "CREATE TABLE $invoices (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        invoice_id VARCHAR(80) NOT NULL,
        order_id BIGINT UNSIGNED NOT NULL,
        chain_code VARCHAR(30) NOT NULL DEFAULT 'TRON',
        token_code VARCHAR(30) NOT NULL DEFAULT 'USDT',
        fiat_currency VARCHAR(10) NOT NULL DEFAULT 'USD',
        fiat_amount DECIMAL(36, 8) NOT NULL DEFAULT 0,
        expected_amount_decimal DECIMAL(36, 8) NOT NULL DEFAULT 0,
        expected_amount_raw BIGINT UNSIGNED NOT NULL DEFAULT 0,
        paid_amount_decimal DECIMAL(36, 8) NOT NULL DEFAULT 0,
        paid_amount_raw BIGINT UNSIGNED NOT NULL DEFAULT 0,
        receiver_address VARCHAR(120) NOT NULL,
        status VARCHAR(50) NOT NULL DEFAULT 'waiting_payment',
        expires_at DATETIME NULL,
        tx_hash VARCHAR(120) NULL,
        paid_at DATETIME NULL,
        confirmed_at DATETIME NULL,
        customer_email VARCHAR(190) NULL,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY invoice_id (invoice_id),
        KEY order_id (order_id),
        KEY status (status),
        KEY tx_hash (tx_hash)
    ) $charset_collate;";

    $sql_tx = "CREATE TABLE $transactions (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        invoice_id VARCHAR(80) NULL,
        order_id BIGINT UNSIGNED NULL,
        chain_code VARCHAR(30) NOT NULL DEFAULT 'TRON',
        token_code VARCHAR(30) NOT NULL DEFAULT 'USDT',
        tx_hash VARCHAR(120) NOT NULL,
        from_address VARCHAR(120) NULL,
        to_address VARCHAR(120) NULL,
        amount_decimal DECIMAL(36, 8) NOT NULL DEFAULT 0,
        amount_raw BIGINT UNSIGNED NOT NULL DEFAULT 0,
        block_number BIGINT UNSIGNED NULL,
        block_timestamp DATETIME NULL,
        confirmations INT UNSIGNED NULL,
        status VARCHAR(50) NOT NULL DEFAULT 'verified',
        raw_response LONGTEXT NULL,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY unique_chain_tx (chain_code, tx_hash),
        KEY invoice_id (invoice_id),
        KEY order_id (order_id)
    ) $charset_collate;";

    $sql2 = "CREATE TABLE $logs (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        invoice_id VARCHAR(80) NULL,
        order_id BIGINT UNSIGNED NULL,
        event_type VARCHAR(80) NOT NULL,
        message TEXT NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (id),
        KEY invoice_id (invoice_id),
        KEY order_id (order_id)
    ) $charset_collate;";

    dbDelta($sql1);
    dbDelta($sql_tx);
    dbDelta($sql2);

    $page_id = get_option('sf_crypto_pay_page_id');
    if (!$page_id || get_post_status($page_id) === false) {
        $existing = get_page_by_path('crypto-pay');
        if ($existing) {
            update_option('sf_crypto_pay_page_id', $existing->ID);
        } else {
            $new_page_id = wp_insert_post(array(
                'post_title'   => 'Crypto Payment',
                'post_name'    => 'crypto-pay',
                'post_content' => '[sf_crypto_pay]',
                'post_status'  => 'publish',
                'post_type'    => 'page',
            ));
            if (!is_wp_error($new_page_id)) {
                update_option('sf_crypto_pay_page_id', $new_page_id);
            }
        }
    }

    // Initialize once and never reset an existing feature epoch.
    add_option(SF_CRYPTO_PAY_WORKSPACE_EPOCH_OPTION, 1, '', false);

    update_option('sf_crypto_pay_db_version', SF_CRYPTO_PAY_VERSION);
}

add_action('admin_init', 'sf_crypto_pay_maybe_upgrade');
function sf_crypto_pay_maybe_upgrade() {
    if (get_option('sf_crypto_pay_db_version') !== SF_CRYPTO_PAY_VERSION) {
        sf_crypto_pay_activate();
    }
}

add_action('plugins_loaded', 'sf_crypto_pay_bootstrap');
function sf_crypto_pay_bootstrap() {
    if (!class_exists('WooCommerce') || !class_exists('WC_Payment_Gateway')) {
        add_action('admin_notices', function () {
            echo '<div class="notice notice-warning"><p><strong>Spatial Flow Crypto Pay Trial:</strong> WooCommerce is required.</p></div>';
        });
        return;
    }

    class SF_Crypto_Pay_Gateway extends WC_Payment_Gateway {
        public function __construct() {
            $this->id                 = 'spatial_flow_crypto';
            $this->method_title       = 'Spatial Flow Crypto Pay';
            $this->method_description = 'Accept USDT on TRON/TRC20 with a custom payment page. Trial version: transaction hash submission, automatic verification, clear rejection reasons, and an admin-only sandbox success mode and TRON Nile/Shasta testnet mode for testing WooCommerce order flow.';
            $this->has_fields         = false;
            $this->supports           = array('products');

            $this->init_form_fields();
            $this->init_settings();

            $this->title        = $this->get_option('title', 'Pay with Crypto');
            $this->description  = $this->get_option('description', 'Pay with USDT on TRON / TRC20.');
            $this->enabled      = $this->get_option('enabled', 'no');

            add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
        }

        /**
         * Save gateway settings and invalidate existing Workspace Tokens only
         * when the Project 2 feature flag actually changes value.
         *
         * @return bool Whether WooCommerce saved changed settings.
         */
        public function process_admin_options() {
            $this->init_settings();
            $previous_flag = $this->get_option(SF_CRYPTO_PAY_WORKSPACE_FLAG_FIELD, 'no');

            $saved = parent::process_admin_options();

            // Reload the persisted settings before comparing the final value.
            $this->init_settings();
            $current_flag = $this->get_option(SF_CRYPTO_PAY_WORKSPACE_FLAG_FIELD, 'no');

            if ($previous_flag !== $current_flag
                && in_array($previous_flag, array('yes', 'no'), true)
                && in_array($current_flag, array('yes', 'no'), true)
                && class_exists('SF_Crypto_Pay_Workspace_Token')) {
                SF_Crypto_Pay_Workspace_Token::increment_feature_epoch();
            }

            return $saved;
        }

        public function init_form_fields() {
            $this->form_fields = array(
                'enabled' => array(
                    'title'   => 'Enable / Disable',
                    'type'    => 'checkbox',
                    'label'   => 'Enable Spatial Flow Crypto Pay',
                    'default' => 'no',
                ),
                'title' => array(
                    'title'       => 'Title',
                    'type'        => 'text',
                    'default'     => 'Pay with Crypto',
                ),
                'description' => array(
                    'title'       => 'Description',
                    'type'        => 'textarea',
                    'default'     => 'Pay with USDT on TRON / TRC20.',
                ),
                'tron_network_mode' => array(
                    'title'       => 'TRON Network Mode',
                    'type'        => 'select',
                    'description' => 'Use Mainnet for real payments. Use Nile Testnet for free chain testing with test USDT. Disable testnet before production.',
                    'default'     => 'mainnet',
                    'desc_tip'    => true,
                    'options'     => array(
                        'mainnet' => 'Mainnet - real USDT',
                        'nile'    => 'Nile Testnet - test USDT',
                        'shasta'  => 'Shasta Testnet - test USDT / custom contract',
                    ),
                ),
                'receiver_address' => array(
                    'title'       => 'TRON Receiver Address',
                    'type'        => 'text',
                    'description' => 'Public TRON address only. For Mainnet, use your real receiver. For Nile/Shasta, use a testnet wallet address. Never enter private keys or seed phrases.',
                    'default'     => '',
                    'desc_tip'    => true,
                ),
                'nile_usdt_contract' => array(
                    'title'       => 'Nile Testnet USDT Contract',
                    'type'        => 'text',
                    'default'     => 'TXYZopYRdj2D9XRtbG411XZZ3kM5VkAeBf',
                    'description' => 'Default is the Nile faucet test USDT contract. Only used when TRON Network Mode is Nile Testnet.',
                    'desc_tip'    => true,
                ),
                'shasta_usdt_contract' => array(
                    'title'       => 'Shasta Testnet USDT Contract',
                    'type'        => 'text',
                    'default'     => '',
                    'description' => 'Optional. Enter a Shasta TRC20 test USDT contract if you use Shasta. Nile is recommended first.',
                    'desc_tip'    => true,
                ),
                'expiry_minutes' => array(
                    'title'       => 'Invoice Expiry Minutes',
                    'type'        => 'number',
                    'default'     => '30',
                ),
                'minimum_confirmations' => array(
                    'title'       => 'Minimum Confirmations',
                    'type'        => 'number',
                    'description' => 'Trial V0.2 uses confirmed TronGrid events. This value is stored for the next worker version.',
                    'default'     => '12',
                    'desc_tip'    => true,
                ),
                'trongrid_api_base' => array(
                    'title'       => 'TronGrid API Base',
                    'type'        => 'text',
                    'default'     => 'https://api.trongrid.io',
                    'description' => 'Advanced override. Leave default/blank unless needed. Testnet mode automatically uses Nile/Shasta API endpoints.',
                    'desc_tip'    => true,
                ),
                'trongrid_api_key' => array(
                    'title'       => 'TronGrid API Key Optional',
                    'type'        => 'password',
                    'default'     => '',
                    'description' => 'Optional. Leave blank for public rate limits.',
                    'desc_tip'    => true,
                ),
                'project2_workspace_enabled' => array(
                    'title'       => 'Project 2 Crypto Workspace',
                    'type'        => 'checkbox',
                    'label'       => 'Enable Project 2 Crypto Workspace',
                    'default'     => 'no',
                    'description' => 'Experimental integration switch. Keep disabled until the Project 2 Workspace implementation and regression review are complete.',
                    'desc_tip'    => true,
                ),
                'sandbox_mode' => array(
                    'title'       => 'Sandbox / Test Mode',
                    'type'        => 'checkbox',
                    'label'       => 'Enable admin-only simulated successful payment button on the crypto payment page',
                    'default'     => 'no',
                    'description' => 'For local/staging testing only. When enabled, WooCommerce managers can simulate a successful crypto payment without a real blockchain transaction. Disable before production.',
                    'desc_tip'    => true,
                ),
            );
        }

        public function process_payment($order_id) {
            $order = wc_get_order($order_id);
            if (!$order) {
                wc_add_notice('Invalid order.', 'error');
                return array('result' => 'failure');
            }

            $order->update_status('on-hold', 'Awaiting USDT-TRC20 crypto payment.');

            if ('yes' === $this->get_option(SF_CRYPTO_PAY_WORKSPACE_FLAG_FIELD, 'no')) {
                // Step 2B: use WooCommerce's canonical order-pay URL only while
                // the experimental Workspace feature flag is explicitly enabled.
                $pay_url = $order->get_checkout_payment_url(false);
            } else {
                // Feature Flag OFF remains byte-for-byte equivalent in behavior
                // to the accepted V0.2.7 legacy /crypto-pay/ redirect contract.
                $page_id = get_option('sf_crypto_pay_page_id');
                $pay_url = $page_id ? get_permalink($page_id) : home_url('/crypto-pay/');
                $pay_url = add_query_arg(array(
                    'order_id' => $order_id,
                    'key'      => $order->get_order_key(),
                ), $pay_url);
            }

            return array(
                'result'   => 'success',
                'redirect' => $pay_url,
            );
        }
    }

    add_filter('woocommerce_payment_gateways', function ($gateways) {
        $gateways[] = 'SF_Crypto_Pay_Gateway';
        return $gateways;
    });

    if (class_exists('SF_Crypto_Pay_Invoice_Service')) {
        SF_Crypto_Pay_Invoice_Service::bootstrap();
    }
    if (class_exists('SF_Crypto_Pay_Payment_Service')) {
        SF_Crypto_Pay_Payment_Service::bootstrap();
    }
    if (class_exists('SF_Crypto_Pay_REST_Controller')) {
        SF_Crypto_Pay_REST_Controller::bootstrap();
    }
    if (class_exists('SF_Crypto_Pay_Response')) {
        SF_Crypto_Pay_Response::bootstrap();
    }
    if (class_exists('SF_Crypto_Pay_Workspace')) {
        SF_Crypto_Pay_Workspace::bootstrap();
    }
}

add_action('wp_enqueue_scripts', 'sf_crypto_pay_assets');
function sf_crypto_pay_assets() {
    if (is_page(get_option('sf_crypto_pay_page_id'))) {
        wp_enqueue_style('sf-crypto-pay', SF_CRYPTO_PAY_URL . 'assets/crypto-pay.css', array(), SF_CRYPTO_PAY_VERSION);
        wp_enqueue_script('sf-crypto-pay', SF_CRYPTO_PAY_URL . 'assets/crypto-pay.js', array(), SF_CRYPTO_PAY_VERSION, true);
    }

    /*
     * Project 2 BIG BATCH B presentation assets are loaded only for the exact
     * feature-flagged Crypto order-pay endpoint. They do not affect normal
     * checkout or another gateway's order-pay page.
     */
    if (!class_exists('SF_Crypto_Pay_Order_Guard')
        || !SF_Crypto_Pay_Order_Guard::is_workspace_enabled()
        || !function_exists('is_wc_endpoint_url')
        || !is_wc_endpoint_url('order-pay')
        || !function_exists('wc_get_order')) {
        return;
    }

    $sf_crypto_order_pay_id = absint(get_query_var('order-pay'));
    $sf_crypto_order_pay_order = $sf_crypto_order_pay_id ? wc_get_order($sf_crypto_order_pay_id) : false;

    if (!SF_Crypto_Pay_Order_Guard::is_crypto_order($sf_crypto_order_pay_order)) {
        return;
    }

    wp_enqueue_style(
        'sf-crypto-project2-workspace',
        SF_CRYPTO_PAY_URL . 'assets/project2-crypto-workspace.css',
        array(),
        SF_CRYPTO_PAY_VERSION
    );
    wp_enqueue_script(
        'sf-crypto-project2-workspace',
        SF_CRYPTO_PAY_URL . 'assets/project2-crypto-workspace.js',
        array(),
        SF_CRYPTO_PAY_VERSION,
        true
    );
}

add_shortcode('sf_crypto_pay', 'sf_crypto_pay_shortcode');
function sf_crypto_pay_shortcode() {
    if (!function_exists('wc_get_order')) {
        return '<div class="sf-crypto-card">WooCommerce is required.</div>';
    }

    $order_id = isset($_GET['order_id']) ? absint($_GET['order_id']) : 0;
    $key = isset($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : '';

    $order = $order_id ? wc_get_order($order_id) : false;
    if (!$order || !$key || !hash_equals($order->get_order_key(), $key)) {
        return '<div class="sf-crypto-card"><h2>Invalid payment link</h2><p>Please return to checkout and try again.</p></div>';
    }

    $invoice = sf_crypto_pay_get_invoice_by_order($order_id);
    $gateway_settings = get_option('woocommerce_spatial_flow_crypto_settings', array());
    $receiver = isset($gateway_settings['receiver_address']) ? trim($gateway_settings['receiver_address']) : '';

    ob_start();
    include SF_CRYPTO_PAY_DIR . 'templates/crypto-pay-page.php';
    return ob_get_clean();
}

function sf_crypto_pay_get_invoice_by_order($order_id) {
    if (class_exists('SF_Crypto_Pay_Invoice_Service')) {
        return SF_Crypto_Pay_Invoice_Service::get_current_invoice($order_id);
    }

    global $wpdb;
    $table = $wpdb->prefix . 'sf_crypto_invoices';
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE order_id = %d ORDER BY id DESC LIMIT 1", $order_id));
}

function sf_crypto_pay_log($invoice_id, $order_id, $event_type, $message) {
    global $wpdb;
    $table = $wpdb->prefix . 'sf_crypto_logs';
    $wpdb->insert($table, array(
        'invoice_id' => $invoice_id,
        'order_id'   => $order_id,
        'event_type' => $event_type,
        'message'    => $message,
        'created_at' => current_time('mysql'),
    ));
}

function sf_crypto_pay_redirect_back_with_error($message) {
    $referer = wp_get_referer() ?: home_url('/crypto-pay/');
    $url = add_query_arg('sf_crypto_error', rawurlencode($message), $referer);
    wp_safe_redirect($url);
    exit;
}

function sf_crypto_pay_is_sandbox_mode_enabled() {
    $settings = get_option('woocommerce_spatial_flow_crypto_settings', array());
    return !empty($settings['sandbox_mode']) && $settings['sandbox_mode'] === 'yes';
}

function sf_crypto_pay_get_tron_network_mode($settings = null) {
    if ($settings === null) {
        $settings = get_option('woocommerce_spatial_flow_crypto_settings', array());
    }
    $mode = isset($settings['tron_network_mode']) ? sanitize_key($settings['tron_network_mode']) : 'mainnet';
    return in_array($mode, array('mainnet', 'nile', 'shasta'), true) ? $mode : 'mainnet';
}

function sf_crypto_pay_get_tron_network_label($mode = null) {
    if ($mode === null) {
        $mode = sf_crypto_pay_get_tron_network_mode();
    }
    if ($mode === 'nile') {
        return 'TRON Nile Testnet / TRC20';
    }
    if ($mode === 'shasta') {
        return 'TRON Shasta Testnet / TRC20';
    }
    return 'TRON / TRC20';
}

function sf_crypto_pay_get_tron_chain_code($mode = null) {
    if ($mode === null) {
        $mode = sf_crypto_pay_get_tron_network_mode();
    }
    if ($mode === 'nile') {
        return 'TRON_NILE';
    }
    if ($mode === 'shasta') {
        return 'TRON_SHASTA';
    }
    return 'TRON';
}

function sf_crypto_pay_get_tron_api_base($settings = null, $mode = null) {
    if ($settings === null) {
        $settings = get_option('woocommerce_spatial_flow_crypto_settings', array());
    }
    if ($mode === null) {
        $mode = sf_crypto_pay_get_tron_network_mode($settings);
    }
    $custom = isset($settings['trongrid_api_base']) ? untrailingslashit(trim((string) $settings['trongrid_api_base'])) : '';
    $defaults = array(
        'mainnet' => 'https://api.trongrid.io',
        'nile'    => 'https://nile.trongrid.io',
        'shasta'  => 'https://api.shasta.trongrid.io',
    );
    if ($mode === 'mainnet') {
        return $custom ? $custom : $defaults['mainnet'];
    }
    // Existing installs may have the mainnet default saved. Ignore that default when testnet mode is selected.
    if ($custom && $custom !== $defaults['mainnet']) {
        return $custom;
    }
    return isset($defaults[$mode]) ? $defaults[$mode] : $defaults['mainnet'];
}

function sf_crypto_pay_get_usdt_contract_hex($settings = null, $mode = null) {
    if ($settings === null) {
        $settings = get_option('woocommerce_spatial_flow_crypto_settings', array());
    }
    if ($mode === null) {
        $mode = sf_crypto_pay_get_tron_network_mode($settings);
    }
    if ($mode === 'nile') {
        $contract = isset($settings['nile_usdt_contract']) && trim((string) $settings['nile_usdt_contract']) !== '' ? trim((string) $settings['nile_usdt_contract']) : 'TXYZopYRdj2D9XRtbG411XZZ3kM5VkAeBf';
        return sf_crypto_pay_normalize_tron_address_to_hex($contract);
    }
    if ($mode === 'shasta') {
        $contract = isset($settings['shasta_usdt_contract']) ? trim((string) $settings['shasta_usdt_contract']) : '';
        return $contract ? sf_crypto_pay_normalize_tron_address_to_hex($contract) : '';
    }
    return '41a614f803b6fd780986a42c78ec9c7f77e6ded13c';
}

add_action('admin_post_nopriv_sf_crypto_generate_invoice', 'sf_crypto_pay_generate_invoice');
add_action('admin_post_sf_crypto_generate_invoice', 'sf_crypto_pay_generate_invoice');
function sf_crypto_pay_generate_invoice() {
    if (!isset($_POST['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'])), 'sf_crypto_generate_invoice')) {
        wp_die('Security check failed.');
    }

    $order_id = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0;
    $key = isset($_POST['order_key']) ? sanitize_text_field(wp_unslash($_POST['order_key'])) : '';
    $order = $order_id ? wc_get_order($order_id) : false;

    if (!$order || !$key || !hash_equals($order->get_order_key(), $key)) {
        wp_die('Invalid order.');
    }

    $result = class_exists('SF_Crypto_Pay_Invoice_Service')
        ? SF_Crypto_Pay_Invoice_Service::create_or_reuse($order)
        : new WP_Error('invoice_service_unavailable', 'Crypto invoice service is unavailable.');

    if (is_wp_error($result)) {
        $message = class_exists('SF_Crypto_Pay_Response')
            ? SF_Crypto_Pay_Response::safe_error_message($result->get_error_code(), $result->get_error_message())
            : $result->get_error_message();
        sf_crypto_pay_redirect_back_with_error($message);
    }

    $invoice = isset($result['invoice']) ? $result['invoice'] : null;
    if (!$invoice || empty($invoice->invoice_id)) {
        sf_crypto_pay_redirect_back_with_error('The crypto payment invoice could not be prepared.');
    }

    $page_id = get_option('sf_crypto_pay_page_id');
    $url = add_query_arg(array(
        'order_id' => $order_id,
        'key'      => $order->get_order_key(),
        'invoice'  => $invoice->invoice_id,
    ), $page_id ? get_permalink($page_id) : home_url('/crypto-pay/'));

    wp_safe_redirect($url);
    exit;
}

add_action('admin_post_sf_crypto_sandbox_success', 'sf_crypto_pay_sandbox_success');
function sf_crypto_pay_sandbox_success() {
    if (!current_user_can('manage_woocommerce')) {
        wp_die('You do not have permission to run sandbox crypto payment tests.');
    }
    if (!sf_crypto_pay_is_sandbox_mode_enabled()) {
        wp_die('Sandbox mode is disabled.');
    }
    if (!isset($_POST['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'])), 'sf_crypto_sandbox_success')) {
        wp_die('Security check failed.');
    }

    $order_id = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0;
    $key = isset($_POST['order_key']) ? sanitize_text_field(wp_unslash($_POST['order_key'])) : '';
    $invoice_id = isset($_POST['invoice_id']) ? sanitize_text_field(wp_unslash($_POST['invoice_id'])) : '';

    $order = $order_id ? wc_get_order($order_id) : false;
    if (!$order || !$key || !hash_equals($order->get_order_key(), $key)) {
        wp_die('Invalid order.');
    }

    $invoice = class_exists('SF_Crypto_Pay_Invoice_Service')
        ? SF_Crypto_Pay_Invoice_Service::get_invoice($invoice_id, $order_id)
        : sf_crypto_pay_get_invoice_by_order($order_id);
    if (!$invoice || !$invoice_id || !hash_equals((string) $invoice->invoice_id, (string) $invoice_id)) {
        wp_die('Invoice not found or invoice mismatch.');
    }

    $result = class_exists('SF_Crypto_Pay_Payment_Service')
        ? SF_Crypto_Pay_Payment_Service::sandbox_success($order, $invoice)
        : new WP_Error('payment_service_unavailable', 'Sandbox payment service is unavailable.');

    if (is_wp_error($result) || empty($result['ok'])) {
        $message = is_wp_error($result)
            ? $result->get_error_message()
            : (!empty($result['message']) ? $result['message'] : 'Sandbox payment simulation failed.');
        wp_die(esc_html($message));
    }

    $fresh_invoice = !empty($result['invoice']) ? $result['invoice'] : $invoice;
    $thank_you_url = add_query_arg(array(
        'sf_crypto_sandbox' => '1',
        'sf_crypto_invoice' => $fresh_invoice->invoice_id,
    ), $order->get_checkout_order_received_url());

    wp_safe_redirect($thank_you_url);
    exit;
}

add_action('admin_post_nopriv_sf_crypto_submit_tx', 'sf_crypto_pay_submit_tx');
add_action('admin_post_sf_crypto_submit_tx', 'sf_crypto_pay_submit_tx');
function sf_crypto_pay_duplicate_context($tx_hash, $order_id) {
    global $wpdb;
    $invoices_table = $wpdb->prefix . 'sf_crypto_invoices';
    $tx_table = $wpdb->prefix . 'sf_crypto_transactions';

    $invoice_row = $wpdb->get_row($wpdb->prepare("SELECT invoice_id, order_id, status FROM $invoices_table WHERE tx_hash = %s AND order_id <> %d LIMIT 1", $tx_hash, $order_id));
    if ($invoice_row) {
        return array(
            'found' => true,
            'source' => 'invoice',
            'invoice_id' => $invoice_row->invoice_id,
            'order_id' => (int) $invoice_row->order_id,
            'status' => $invoice_row->status,
        );
    }

    $tx_row = $wpdb->get_row($wpdb->prepare("SELECT invoice_id, order_id, status FROM $tx_table WHERE tx_hash = %s AND order_id <> %d LIMIT 1", $tx_hash, $order_id));
    if ($tx_row) {
        return array(
            'found' => true,
            'source' => 'transaction',
            'invoice_id' => $tx_row->invoice_id,
            'order_id' => (int) $tx_row->order_id,
            'status' => $tx_row->status,
        );
    }

    return array('found' => false);
}

function sf_crypto_pay_submit_tx() {
    if (!isset($_POST['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'])), 'sf_crypto_submit_tx')) {
        wp_die('Security check failed.');
    }

    $order_id = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0;
    $key = isset($_POST['order_key']) ? sanitize_text_field(wp_unslash($_POST['order_key'])) : '';
    $tx_hash = isset($_POST['tx_hash']) ? strtolower(sanitize_text_field(wp_unslash($_POST['tx_hash']))) : '';

    $order = $order_id ? wc_get_order($order_id) : false;
    if (!$order || !$key || !hash_equals($order->get_order_key(), $key)) {
        wp_die('Invalid order.');
    }

    $invoice = sf_crypto_pay_get_invoice_by_order($order_id);
    if (!$invoice) {
        wp_die('Invoice not found.');
    }

    $result = class_exists('SF_Crypto_Pay_Payment_Service')
        ? SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, $tx_hash)
        : new WP_Error('payment_service_unavailable', 'Payment verification service is unavailable.');

    if (is_wp_error($result)) {
        $message = class_exists('SF_Crypto_Pay_Response')
            ? SF_Crypto_Pay_Response::safe_error_message($result->get_error_code(), $result->get_error_message())
            : $result->get_error_message();
        sf_crypto_pay_redirect_back_with_error($message);
    }

    if (empty($result['ok'])) {
        $message = !empty($result['message']) ? $result['message'] : 'Payment verification could not be completed.';
        sf_crypto_pay_redirect_back_with_error($message);
    }

    $fresh_invoice = !empty($result['invoice']) ? $result['invoice'] : sf_crypto_pay_get_invoice_by_order($order_id);
    $thank_you_url = add_query_arg(array(
        'sf_crypto_verified' => '1',
        'sf_crypto_invoice'  => $fresh_invoice ? $fresh_invoice->invoice_id : $invoice->invoice_id,
    ), $order->get_checkout_order_received_url());

    wp_safe_redirect($thank_you_url);
    exit;
}


/**
 * Backward-compatible verifier entrypoint.
 *
 * M5 keeps the V0.3.0 function symbol, but the implementation is now entirely
 * delegated to Crypto Payment Core. No legacy verifier algorithm remains here.
 */
function sf_crypto_pay_verify_tron_usdt_payment($tx_hash, $receiver_address, $expected_amount_raw, $invoice_created_at = '') {
    if (!class_exists('SF_Crypto_Pay_Core_Bridge')) {
        return array(
            'ok' => false,
            'code' => 'verification_unavailable',
            'message' => 'Payment verification service is unavailable.',
        );
    }

    return SF_Crypto_Pay_Core_Bridge::verify_tron_usdt_payment(
        (string) $tx_hash,
        (string) $receiver_address,
        (string) $expected_amount_raw,
        (string) $invoice_created_at
    );
}


function sf_crypto_pay_hex_to_decimal_string($hex) {
    if (!class_exists('SF_Crypto_Pay_Core_Bridge') || !SF_Crypto_Pay_Core_Bridge::core_available()) {
        return '';
    }
    return \CryptoPaymentCore\Support\DecimalInteger::fromHex((string) $hex);
}


function sf_crypto_pay_decimal_string_multiply_small($num, $multiplier) {
    if (!class_exists('SF_Crypto_Pay_Core_Bridge') || !SF_Crypto_Pay_Core_Bridge::core_available()) {
        return '0';
    }
    return \CryptoPaymentCore\Support\DecimalInteger::multiplySmall((string) $num, (int) $multiplier);
}


function sf_crypto_pay_decimal_string_add_small($num, $add) {
    if (!class_exists('SF_Crypto_Pay_Core_Bridge') || !SF_Crypto_Pay_Core_Bridge::core_available()) {
        return '0';
    }
    return \CryptoPaymentCore\Support\DecimalInteger::addSmall((string) $num, (int) $add);
}


function sf_crypto_pay_format_tron_address_for_display($address) {
    if (!class_exists('SF_Crypto_Pay_Core_Bridge') || !SF_Crypto_Pay_Core_Bridge::core_available()) {
        return trim((string) $address);
    }
    return \CryptoPaymentCore\Tron\AddressCodec::formatForDisplay((string) $address);
}


function sf_crypto_pay_hex_to_base58check($hex) {
    if (!class_exists('SF_Crypto_Pay_Core_Bridge') || !SF_Crypto_Pay_Core_Bridge::core_available()) {
        return '';
    }
    return \CryptoPaymentCore\Tron\AddressCodec::hexToBase58Check((string) $hex);
}


function sf_crypto_pay_base58check_encode($payload) {
    if (!class_exists('SF_Crypto_Pay_Core_Bridge') || !SF_Crypto_Pay_Core_Bridge::core_available()) {
        return '';
    }
    return \CryptoPaymentCore\Tron\AddressCodec::base58CheckEncode((string) $payload);
}


function sf_crypto_pay_raw_usdt_to_decimal($raw) {
    if (!class_exists('SF_Crypto_Pay_Core_Bridge') || !SF_Crypto_Pay_Core_Bridge::core_available()) {
        return '0.000000';
    }
    return \CryptoPaymentCore\Token\UsdtAmount::rawToDecimal((string) $raw);
}


function sf_crypto_pay_compare_integer_strings($a, $b) {
    if (!class_exists('SF_Crypto_Pay_Core_Bridge') || !SF_Crypto_Pay_Core_Bridge::core_available()) {
        return 0;
    }
    return \CryptoPaymentCore\Support\DecimalInteger::compare((string) $a, (string) $b);
}


function sf_crypto_pay_normalize_tron_address_to_hex($address) {
    if (!class_exists('SF_Crypto_Pay_Core_Bridge') || !SF_Crypto_Pay_Core_Bridge::core_available()) {
        return '';
    }
    return \CryptoPaymentCore\Tron\AddressCodec::normalizeToHex((string) $address);
}


function sf_crypto_pay_base58check_decode($input) {
    if (!class_exists('SF_Crypto_Pay_Core_Bridge') || !SF_Crypto_Pay_Core_Bridge::core_available()) {
        return false;
    }
    return \CryptoPaymentCore\Tron\AddressCodec::base58CheckDecode((string) $input);
}

add_action('woocommerce_thankyou_spatial_flow_crypto', 'sf_crypto_pay_thankyou_message', 5);
function sf_crypto_pay_thankyou_message($order_id) {
    $order = wc_get_order($order_id);
    if (!$order) {
        return;
    }
    $tx_hash = $order->get_meta('_sf_crypto_tx_hash');
    $status = $order->get_meta('_sf_crypto_status');
    if (!$tx_hash) {
        return;
    }
    if ($status === 'paid_confirmed') {
        $is_sandbox = $order->get_meta('_sf_crypto_sandbox_test') === 'yes' || strpos((string) $tx_hash, 'sandbox_') === 0;
        echo '<div class="sf-crypto-thankyou-notice" style="margin: 18px 0; padding: 16px 18px; border: 1px solid #d6eadc; background: #f0fbf3; border-radius: 12px;">';
        if ($is_sandbox) {
            echo '<strong>Sandbox crypto payment simulated.</strong><br>';
            echo 'This order was marked paid by admin-only test mode. No real blockchain payment was made. Simulated reference: <code>' . esc_html($tx_hash) . '</code>';
        } else {
            echo '<strong>Crypto payment verified.</strong><br>';
            echo 'Your USDT-TRC20 payment has been verified automatically. Transaction hash: <code>' . esc_html($tx_hash) . '</code>';
        }
        echo '</div>';
        return;
    }
    if ($status === 'manual_review' || $status === 'tx_submitted') {
        echo '<div class="sf-crypto-thankyou-notice" style="margin: 18px 0; padding: 16px 18px; border: 1px solid #eadfbf; background: #fff9ec; border-radius: 12px;">';
        echo '<strong>Crypto payment proof submitted.</strong><br>';
        echo 'Your order is waiting for manual crypto payment review. Transaction hash: <code>' . esc_html($tx_hash) . '</code>';
        echo '</div>';
    }
}

add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($links) {
    $settings_url = admin_url('admin.php?page=wc-settings&tab=checkout&section=spatial_flow_crypto');
    array_unshift($links, '<a href="' . esc_url($settings_url) . '">Settings</a>');
    return $links;
});
