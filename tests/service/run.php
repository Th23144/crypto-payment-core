<?php
require_once dirname(__DIR__) . '/regression/bootstrap.php';

if (!class_exists('WC_Order')) {
    class WC_Order {
        private int $id;
        private string $paymentMethod;
        private string $status;
        private bool $paid;
        private array $meta = array();
        public array $notes = array();
        public int $saveCount = 0;
        public int $paymentCompleteCount = 0;

        public function __construct(int $id, string $paymentMethod = 'spatial_flow_crypto', string $status = 'on-hold', bool $paid = false) {
            $this->id = $id;
            $this->paymentMethod = $paymentMethod;
            $this->status = $status;
            $this->paid = $paid;
        }
        public function get_id() { return $this->id; }
        public function get_payment_method() { return $this->paymentMethod; }
        public function get_status() { return $this->status; }
        public function set_status(string $status): void { $this->status = $status; }
        public function is_paid() { return $this->paid; }
        public function set_paid(bool $paid): void { $this->paid = $paid; }
        public function get_meta($key, $single = true) { return $this->meta[$key] ?? ''; }
        public function update_meta_data($key, $value): void { $this->meta[$key] = $value; }
        public function delete_meta_data($key): void { unset($this->meta[$key]); }
        public function add_order_note($note): void { $this->notes[] = (string) $note; }
        public function save(): void { $this->saveCount++; }
        public function payment_complete($transactionId = ''): void { $this->paymentCompleteCount++; $this->paid = true; $this->status = 'processing'; }
    }
}

final class ServiceSuite {
    private int $passed = 0;
    private int $failed = 0;

    public function run(string $name, callable $fn): void {
        sf_test_reset_environment();
        try {
            $fn($this);
            $this->passed++;
            echo "PASS  {$name}\n";
        } catch (Throwable $e) {
            $this->failed++;
            echo "FAIL  {$name}\n      {$e->getMessage()}\n";
        }
    }
    public function same($expected, $actual, string $message = ''): void {
        if ($expected !== $actual) {
            throw new RuntimeException(($message ? $message . ' — ' : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
        }
    }
    public function true($value): void { $this->same(true, $value); }
    public function wpErrorCode($value, string $expected): void {
        if (!is_wp_error($value)) throw new RuntimeException('expected WP_Error');
        $this->same($expected, $value->get_error_code());
    }
    public function finish(): int { echo "\n{$this->passed} passed, {$this->failed} failed\n"; return $this->failed ? 1 : 0; }
}

function invoice_for(int $orderId, string $status = 'waiting_payment', string $tx = ''): object {
    return (object) array(
        'invoice_id' => 'inv_' . $orderId . '_test',
        'order_id' => $orderId,
        'chain_code' => 'TRON',
        'token_code' => 'USDT',
        'receiver_address' => '412222222222222222222222222222222222222222',
        'expected_amount_raw' => '12500000',
        'expected_amount_decimal' => '12.500000',
        'paid_amount_raw' => '12500000',
        'paid_amount_decimal' => '12.500000',
        'created_at' => '2026-09-20 00:00:00',
        'status' => $status,
        'tx_hash' => $tx,
        'paid_at' => null,
    );
}

$s = new ServiceSuite();
$s->run('order guard accepts unpaid crypto order', function ($t) {
    $order = new WC_Order(101);
    $t->true(SF_Crypto_Pay_Order_Guard::validate_workspace_order($order, false));
});
$s->run('order guard rejects wrong gateway', function ($t) {
    $order = new WC_Order(102, 'cod');
    $t->wpErrorCode(SF_Crypto_Pay_Order_Guard::validate_workspace_order($order, false), 'sf_crypto_wrong_gateway');
});
$s->run('order guard rejects paid order', function ($t) {
    $order = new WC_Order(103, 'spatial_flow_crypto', 'processing', true);
    $t->wpErrorCode(SF_Crypto_Pay_Order_Guard::validate_workspace_order($order, false), 'sf_crypto_order_paid');
});
$s->run('order guard rejects terminal unpaid state', function ($t) {
    $order = new WC_Order(104, 'spatial_flow_crypto', 'cancelled', false);
    $t->wpErrorCode(SF_Crypto_Pay_Order_Guard::validate_workspace_order($order, false), 'sf_crypto_order_terminal');
});
$s->run('workspace payable-status filter stays gateway and flag scoped', function ($t) {
    $order = new WC_Order(105, 'spatial_flow_crypto', 'on-hold', false);
    $t->same(array('pending'), SF_Crypto_Pay_Order_Guard::filter_valid_order_statuses_for_payment(array('pending'), $order));
    $GLOBALS['sf_test_options']['woocommerce_spatial_flow_crypto_settings']['project2_workspace_enabled'] = 'yes';
    $t->same(array('pending', 'on-hold'), SF_Crypto_Pay_Order_Guard::filter_valid_order_statuses_for_payment(array('pending'), $order));
});
$s->run('malformed tx hash does not mutate order or invoice', function ($t) {
    $order = new WC_Order(106);
    $invoice = invoice_for(106);
    $result = SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, 'not-a-hash');
    $t->same(false, $result['ok']);
    $t->same('invalid_format', $result['code']);
    $t->same('waiting_payment', $invoice->status);
    $t->same(0, count($order->notes));
    $t->same(0, $order->saveCount);
});
$s->run('exact repeat of confirmed payment is idempotent success', function ($t) {
    $tx = str_repeat('a', 64);
    $order = new WC_Order(107, 'spatial_flow_crypto', 'processing', true);
    $order->update_meta_data('_sf_crypto_tx_hash', $tx);
    $invoice = invoice_for(107, 'paid_confirmed', $tx);
    $result = SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, $tx);
    $t->same(true, $result['ok']);
    $t->same('payment_already_confirmed', $result['code']);
    $t->same(0, $order->paymentCompleteCount);
});
$s->run('paid order with unrelated tx is never claimed as crypto success', function ($t) {
    $order = new WC_Order(108, 'spatial_flow_crypto', 'processing', true);
    $order->update_meta_data('_sf_crypto_tx_hash', str_repeat('b', 64));
    $invoice = invoice_for(108, 'paid_confirmed', str_repeat('b', 64));
    $t->wpErrorCode(SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, str_repeat('c', 64)), 'sf_crypto_order_already_paid');
});
$s->run('invoice/order mismatch fails closed', function ($t) {
    $order = new WC_Order(109);
    $invoice = invoice_for(999);
    $t->wpErrorCode(SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, str_repeat('d', 64)), 'invoice_mismatch');
});
$s->run('manual-review invoice blocks customer verification path', function ($t) {
    $order = new WC_Order(110);
    $invoice = invoice_for(110, 'manual_review');
    $t->wpErrorCode(SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, str_repeat('e', 64)), 'manual_review');
});
$s->run('provider error detail is mapped to customer-safe message', function ($t) {
    $t->same('Payment verification is temporarily unavailable. Please try again shortly.', SF_Crypto_Pay_Payment_Service::customer_message('tron_api_error'));
    $t->same('Payment verification requires store review.', SF_Crypto_Pay_Payment_Service::customer_message('some_internal_failure'));
});

exit($s->finish());
