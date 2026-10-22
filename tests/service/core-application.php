<?php
require_once dirname(__DIR__) . '/regression/bootstrap.php';

if (!function_exists('get_current_blog_id')) {
    function get_current_blog_id() { return 1; }
}
if (!function_exists('wp_generate_password')) {
    function wp_generate_password($length = 12, $special_chars = true, $extra_special_chars = false) {
        static $counter = 0;
        $counter++;
        return str_pad('m5' . $counter, (int) $length, 'x');
    }
}

if (!class_exists('WC_Order')) {
    class WC_Order {
        private int $id;
        private string $paymentMethod = 'spatial_flow_crypto';
        private string $status = 'on-hold';
        private bool $paid = false;
        private array $meta = array();
        public array $notes = array();
        public int $saveCount = 0;
        public function __construct(int $id) { $this->id = $id; }
        public function get_id() { return $this->id; }
        public function get_payment_method() { return $this->paymentMethod; }
        public function get_status() { return $this->status; }
        public function is_paid() { return $this->paid; }
        public function get_total() { return '12.50'; }
        public function get_currency() { return 'USD'; }
        public function get_billing_email() { return 'buyer@example.test'; }
        public function get_meta($key, $single = true) { return $this->meta[$key] ?? ''; }
        public function update_meta_data($key, $value): void { $this->meta[$key] = $value; }
        public function delete_meta_data($key): void { unset($this->meta[$key]); }
        public function add_order_note($note): void { $this->notes[] = (string) $note; }
        public function save(): void { $this->saveCount++; }
    }
}

$GLOBALS['m5_orders'] = array();
if (!function_exists('wc_get_order')) {
    function wc_get_order($orderId) { return $GLOBALS['m5_orders'][(int) $orderId] ?? false; }
}

final class M5Wpdb {
    public string $prefix = 'wp_';
    public array $invoices = array();
    public array $logs = array();
    private int $nextInvoiceId = 1;
    private int $nextLogId = 1;

    public function prepare($query, ...$args) { return array('query' => $query, 'args' => $args); }
    public function get_charset_collate() { return ''; }
    public function get_var($prepared) {
        $query = is_array($prepared) ? (string) $prepared['query'] : (string) $prepared;
        if (str_contains($query, 'GET_LOCK')) return '1';
        if (str_contains($query, 'RELEASE_LOCK')) return '1';
        return null;
    }
    public function get_row($prepared) {
        $query = is_array($prepared) ? (string) $prepared['query'] : (string) $prepared;
        $args = is_array($prepared) ? ($prepared['args'] ?? array()) : array();
        if (!str_contains($query, 'sf_crypto_invoices')) return null;

        if (str_contains($query, 'WHERE invoice_id = %s AND order_id = %d')) {
            $invoiceId = (string) ($args[0] ?? '');
            $orderId = (int) ($args[1] ?? 0);
            $row = $this->invoices[$invoiceId] ?? null;
            return $row && (int) $row->order_id === $orderId ? clone $row : null;
        }
        if (str_contains($query, 'WHERE invoice_id = %s')) {
            $invoiceId = (string) ($args[0] ?? '');
            return isset($this->invoices[$invoiceId]) ? clone $this->invoices[$invoiceId] : null;
        }
        if (str_contains($query, 'WHERE order_id = %d ORDER BY id DESC')) {
            $orderId = (int) ($args[0] ?? 0);
            $matches = array_values(array_filter($this->invoices, fn($row) => (int) $row->order_id === $orderId));
            usort($matches, fn($a, $b) => (int) $b->id <=> (int) $a->id);
            return $matches ? clone $matches[0] : null;
        }
        return null;
    }
    public function insert($table, $data) {
        if (str_ends_with($table, 'sf_crypto_invoices')) {
            $invoiceId = (string) $data['invoice_id'];
            if (isset($this->invoices[$invoiceId])) return false;
            $data['id'] = $this->nextInvoiceId++;
            $this->invoices[$invoiceId] = (object) $data;
            return 1;
        }
        if (str_ends_with($table, 'sf_crypto_logs')) {
            $data['id'] = $this->nextLogId++;
            $this->logs[] = $data;
            return 1;
        }
        return false;
    }
    public function update($table, $data, $where) {
        if (!str_ends_with($table, 'sf_crypto_invoices')) return false;
        $invoiceId = (string) ($where['invoice_id'] ?? '');
        if (!isset($this->invoices[$invoiceId])) return false;
        foreach ($data as $key => $value) $this->invoices[$invoiceId]->{$key} = $value;
        return 1;
    }
}

final class M5Suite {
    private int $passed = 0;
    private int $failed = 0;
    public function run(string $name, callable $fn): void {
        try { m5_reset(); $fn($this); $this->passed++; echo "PASS  {$name}\n"; }
        catch (Throwable $e) { $this->failed++; echo "FAIL  {$name}\n      {$e->getMessage()}\n"; }
    }
    public function same($expected, $actual, string $message = ''): void {
        if ($expected !== $actual) throw new RuntimeException(($message ? $message . ' — ' : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
    public function true($actual, string $message = ''): void { $this->same(true, $actual, $message); }
    public function wpErrorCode($actual, string $code): void { if (!is_wp_error($actual)) throw new RuntimeException('expected WP_Error'); $this->same($code, $actual->get_error_code()); }
    public function finish(): int { echo "\n{$this->passed} passed, {$this->failed} failed\n"; return $this->failed ? 1 : 0; }
}

function m5_reset(): void {
    global $wpdb;
    sf_test_reset_environment();
    $GLOBALS['sf_test_options']['woocommerce_spatial_flow_crypto_settings']['receiver_address'] = '412222222222222222222222222222222222222222';
    $GLOBALS['sf_test_options']['woocommerce_spatial_flow_crypto_settings']['expiry_minutes'] = '30';
    $wpdb = new M5Wpdb();
    $GLOBALS['m5_orders'] = array();
}
function m5_order(int $id): WC_Order {
    $order = new WC_Order($id);
    $GLOBALS['m5_orders'][$id] = $order;
    return $order;
}

$s = new M5Suite();

$s->run('Woo invoice creation is driven by Core create application flow', function ($t) {
    global $wpdb;
    $order = m5_order(401);
    $result = SF_Crypto_Pay_Invoice_Service::create_or_reuse($order);
    if (is_wp_error($result)) throw new RuntimeException($result->get_error_code() . ': ' . $result->get_error_message());
    $t->same(true, $result['created']);
    $t->same('waiting_payment', $result['invoice']->status);
    $t->same('12500000', (string) $result['invoice']->expected_amount_raw);
    $t->same(1, count($wpdb->invoices));
    $t->same('core_application', SF_Crypto_Pay_Core_Application::last_backend());
    $t->same((string) $result['invoice']->invoice_id, (string) $order->get_meta('_sf_crypto_invoice_id', true));
    $context=$order->get_meta('_sf_crypto_invoice_context_v1', true);
    $t->true(is_array($context), 'new invoice must freeze a payment context');
    $t->same((string) $result['invoice']->invoice_id, $context['invoice_id']);
    $t->same((string) $result['invoice']->expires_at, $context['expires_at_utc']);
    $t->same('TRON', $context['chain_code']);
    $t->same('41a614f803b6fd780986a42c78ec9c7f77e6ded13c', $context['contract_hex']);
    $t->same('https://api.trongrid.io', $context['provider_base']);
    $t->same(1, count(array_filter($order->notes, fn($n) => str_contains($n, 'Crypto invoice created'))));
});

$s->run('repeated Woo create reuses the same Core payment/invoice', function ($t) {
    global $wpdb;
    $order = m5_order(402);
    $first = SF_Crypto_Pay_Invoice_Service::create_or_reuse($order);
    $second = SF_Crypto_Pay_Invoice_Service::create_or_reuse($order);
    if (is_wp_error($first) || is_wp_error($second)) throw new RuntimeException('unexpected create error');
    $t->same(true, $first['created']);
    $t->same(false, $second['created']);
    $t->same((string) $first['invoice']->invoice_id, (string) $second['invoice']->invoice_id);
    $t->same(1, count($wpdb->invoices));
    $t->same((string) $first['invoice']->invoice_id, $order->get_meta('_sf_crypto_invoice_context_v1', true)['invoice_id']);
    $t->same(1, count(array_filter($order->notes, fn($n) => str_contains($n, 'Crypto invoice created'))));
});

$s->run('cancelled legacy invoice can be replaced through Core create', function ($t) {
    global $wpdb;
    $order = m5_order(403);
    $first = SF_Crypto_Pay_Invoice_Service::create_or_reuse($order);
    if (is_wp_error($first)) throw new RuntimeException($first->get_error_message());
    $wpdb->invoices[$first['invoice']->invoice_id]->status = 'cancelled';
    $second = SF_Crypto_Pay_Invoice_Service::create_or_reuse($order);
    if (is_wp_error($second)) throw new RuntimeException($second->get_error_message());
    $t->same(true, $second['created']);
    $t->same(false, hash_equals((string) $first['invoice']->invoice_id, (string) $second['invoice']->invoice_id));
    $t->same(2, count($wpdb->invoices));
});

$s->run('paid_confirmed invoice on unpaid Woo order fails closed instead of creating another invoice', function ($t) {
    global $wpdb;
    $order = m5_order(404);
    $first = SF_Crypto_Pay_Invoice_Service::create_or_reuse($order);
    if (is_wp_error($first)) throw new RuntimeException($first->get_error_message());
    $wpdb->invoices[$first['invoice']->invoice_id]->status = 'paid_confirmed';
    $result = SF_Crypto_Pay_Invoice_Service::create_or_reuse($order);
    $t->wpErrorCode($result, 'manual_review');
    $t->same(1, count($wpdb->invoices));
});

exit($s->finish());
