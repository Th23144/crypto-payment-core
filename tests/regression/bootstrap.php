<?php
/**
 * Minimal WordPress compatibility shim for testing the imported V0.3.0 plugin
 * without booting WordPress or WooCommerce.
 *
 * This file intentionally implements only the functions used by regression
 * tests. Runtime production behavior still comes from WordPress/WooCommerce.
 */

if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/wp-stub/');
}

final class WP_Error {
    private string $code;
    private string $message;

    public function __construct($code = '', $message = '') {
        $this->code = (string) $code;
        $this->message = (string) $message;
    }

    public function get_error_code() {
        return $this->code;
    }

    public function get_error_message() {
        return $this->message;
    }
}

$GLOBALS['sf_test_options'] = array();
$GLOBALS['sf_test_remote_get_queue'] = array();
$GLOBALS['sf_test_remote_post_queue'] = array();
$GLOBALS['sf_test_hooks'] = array();

function is_wp_error($thing) { return $thing instanceof WP_Error; }
function plugin_dir_path($file) { return rtrim(dirname($file), '/\\') . DIRECTORY_SEPARATOR; }
function plugin_dir_url($file) { return 'https://example.test/plugins/' . basename(dirname($file)) . '/'; }
function register_activation_hook($file, $callback) { $GLOBALS['sf_test_hooks'][] = array('activation', $callback); }
function add_action($hook, $callback, $priority = 10, $accepted_args = 1) { $GLOBALS['sf_test_hooks'][] = array('action', $hook, $callback); return true; }
function add_filter($hook, $callback, $priority = 10, $accepted_args = 1) { $GLOBALS['sf_test_hooks'][] = array('filter', $hook, $callback); return true; }
function add_shortcode($tag, $callback) { $GLOBALS['sf_test_hooks'][] = array('shortcode', $tag, $callback); return true; }
function plugin_basename($file) { return basename(dirname($file)) . '/' . basename($file); }
function sanitize_key($key) { return strtolower(preg_replace('/[^a-z0-9_\-]/', '', (string) $key)); }
function untrailingslashit($value) { return rtrim((string) $value, '/\\'); }
function wp_json_encode($value, $flags = 0, $depth = 512) { return json_encode($value, $flags, $depth); }
function get_gmt_from_date($date_string) { return (string) $date_string; }
function current_time($type, $gmt = 0) { return $type === 'timestamp' ? time() : gmdate('Y-m-d H:i:s'); }
function get_option($name, $default = false) { return array_key_exists($name, $GLOBALS['sf_test_options']) ? $GLOBALS['sf_test_options'][$name] : $default; }
function update_option($name, $value) { $GLOBALS['sf_test_options'][$name] = $value; return true; }
function add_option($name, $value) { if (!array_key_exists($name, $GLOBALS['sf_test_options'])) { $GLOBALS['sf_test_options'][$name] = $value; return true; } return false; }
function delete_option($name) { if (array_key_exists($name, $GLOBALS['sf_test_options'])) { unset($GLOBALS['sf_test_options'][$name]); return true; } return false; }
function absint($value) { return abs((int) $value); }
function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
function wp_unslash($value) { return $value; }
function wp_remote_retrieve_response_code($response) { return isset($response['response']['code']) ? (int) $response['response']['code'] : 0; }
function wp_remote_retrieve_body($response) { return isset($response['body']) ? (string) $response['body'] : ''; }
function wp_remote_get($url, $args = array()) {
    if (!$GLOBALS['sf_test_remote_get_queue']) {
        return new WP_Error('test_no_remote_get', 'No mocked GET response queued for ' . $url);
    }
    $response = array_shift($GLOBALS['sf_test_remote_get_queue']);
    if (is_callable($response)) {
        return $response($url, $args);
    }
    return $response;
}
function wp_remote_post($url, $args = array()) {
    if (!$GLOBALS['sf_test_remote_post_queue']) {
        return new WP_Error('test_no_remote_post', 'No mocked POST response queued for ' . $url);
    }
    $response = array_shift($GLOBALS['sf_test_remote_post_queue']);
    if (is_callable($response)) {
        return $response($url, $args);
    }
    return $response;
}

function sf_test_http_json(array $payload, int $status = 200): array {
    return array(
        'response' => array('code' => $status),
        'body' => json_encode($payload, JSON_UNESCAPED_SLASHES),
    );
}

function sf_test_reset_environment(): void {
    $GLOBALS['sf_test_options'] = array(
        'woocommerce_spatial_flow_crypto_settings' => array(
            'tron_network_mode' => 'mainnet',
            'trongrid_api_base' => 'https://api.trongrid.io',
            'trongrid_api_key' => '',
        ),
    );
    $GLOBALS['sf_test_remote_get_queue'] = array();
    $GLOBALS['sf_test_remote_post_queue'] = array();
}

$plugin = getenv('SF_TEST_PLUGIN_PATH');
if (!$plugin) {
    $plugin = dirname(__DIR__, 2) . '/integrations/woocommerce/spatial-flow-crypto-pay/spatial-flow-crypto-pay.php';
}
require_once $plugin;
sf_test_reset_environment();
