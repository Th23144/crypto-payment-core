<?php
require_once dirname(__DIR__) . '/regression/bootstrap.php';

if (!class_exists('WC_Order')) {
    class WC_Order {
        private int $id;
        private array $meta = array();
        public function __construct(int $id) { $this->id = $id; }
        public function get_id() { return $this->id; }
        public function get_meta($key, $single = true) { return $this->meta[$key] ?? ''; }
        public function update_meta_data($key, $value): void { $this->meta[$key] = $value; }
    }
}

final class MapperSuite {
    private int $passed = 0;
    private int $failed = 0;
    public function run(string $name, callable $fn): void {
        try { $fn($this); $this->passed++; echo "PASS  {$name}\n"; }
        catch (Throwable $e) { $this->failed++; echo "FAIL  {$name}\n      {$e->getMessage()}\n"; }
    }
    public function same($expected, $actual): void { if ($expected !== $actual) throw new RuntimeException('expected ' . var_export($expected,true) . ', got ' . var_export($actual,true)); }
    public function true($actual): void { $this->same(true, $actual); }
    public function finish(): int { echo "\n{$this->passed} passed, {$this->failed} failed\n"; return $this->failed ? 1 : 0; }
}

function mapper_invoice(int $orderId, string $status = 'waiting_payment', string $tx = ''): object {
    return (object) array(
        'invoice_id' => 'inv_' . $orderId . '_map',
        'order_id' => $orderId,
        'chain_code' => 'TRON',
        'token_code' => 'USDT',
        'fiat_currency' => 'USD',
        'fiat_amount' => '12.50000000',
        'expected_amount_decimal' => '12.500000',
        'expected_amount_raw' => '12500000',
        'paid_amount_decimal' => $status === 'paid_confirmed' ? '12.500000' : '0',
        'paid_amount_raw' => $status === 'paid_confirmed' ? '12500000' : '0',
        'receiver_address' => '412222222222222222222222222222222222222222',
        'status' => $status,
        'tx_hash' => $tx,
        'paid_at' => $status === 'paid_confirmed' ? '2026-09-20 00:10:00' : null,
        'confirmed_at' => $status === 'paid_confirmed' ? '2026-09-20 00:10:00' : null,
        'created_at' => '2026-09-20 00:00:00',
    );
}

$s = new MapperSuite();
$s->run('legacy waiting invoice maps into Core aggregate', function ($t) {
    $order = new WC_Order(301);
    $payment = SF_Crypto_Pay_Domain_Mapper::to_core_payment($order, mapper_invoice(301));
    if (is_wp_error($payment)) throw new RuntimeException($payment->get_error_message());
    $t->same('woo:1:301', $payment->id());
    $t->same('woocommerce:1:301', $payment->externalReference());
    $t->same('waiting_payment', $payment->status());
    $t->same('12500000', $payment->invoice()->expectedAmount()->raw());
});
$s->run('legacy paid invoice preserves settlement reference and amount', function ($t) {
    $tx = str_repeat('a', 64);
    $order = new WC_Order(302);
    $payment = SF_Crypto_Pay_Domain_Mapper::to_core_payment($order, mapper_invoice(302, 'paid_confirmed', $tx));
    if (is_wp_error($payment)) throw new RuntimeException($payment->get_error_message());
    $t->same('paid_confirmed', $payment->status());
    $t->same($tx, $payment->invoice()->transactionHash());
    $t->same('12500000', $payment->invoice()->paidAmount()->raw());
});
$s->run('Core aggregate projects back to legacy keys without renaming them', function ($t) {
    $order = new WC_Order(303);
    $payment = SF_Crypto_Pay_Domain_Mapper::to_core_payment($order, mapper_invoice(303));
    if (is_wp_error($payment)) throw new RuntimeException($payment->get_error_message());
    $projection = SF_Crypto_Pay_Domain_Mapper::legacy_projection($payment);
    if (is_wp_error($projection)) throw new RuntimeException($projection->get_error_message());
    $t->same('waiting_payment', $projection['invoice']['status']);
    $t->same('inv_303_map', $projection['order_meta']['_sf_crypto_invoice_id']);
    $t->same('TRON', $projection['order_meta']['_sf_crypto_chain']);
    $t->same('USDT', $projection['order_meta']['_sf_crypto_token']);
    $t->same('12.500000', $projection['order_meta']['_sf_crypto_expected_amount']);
});

$s->run('legacy tx_submitted hydrates as retryable waiting_payment in Core', function ($t) {
    $tx = str_repeat('b', 64);
    $order = new WC_Order(304);
    $payment = SF_Crypto_Pay_Domain_Mapper::to_core_payment($order, mapper_invoice(304, 'tx_submitted', $tx));
    if (is_wp_error($payment)) throw new RuntimeException($payment->get_error_message());
    $t->same('waiting_payment', $payment->status());
    $t->same($tx, $payment->invoice()->transactionHash());
});


// Issue #11 — persisted Woo expiry must reach Core unchanged.
$s->run('Woo legacy expiry is hydrated as immutable Core UTC deadline', function ($t) {
    $order=new WC_Order(305);
    $invoice=mapper_invoice(305);
    $invoice->expires_at='2026-09-20 01:00:00';
    $payment=SF_Crypto_Pay_Domain_Mapper::to_core_payment($order,$invoice);
    if (is_wp_error($payment)) throw new RuntimeException($payment->get_error_message());
    $t->same('2026-09-20T01:00:00+00:00', $payment->invoice()->expiresAt()->format(DATE_ATOM));
});
$s->run('invalid Woo expiry fails closed instead of being silently dropped', function ($t) {
    $order=new WC_Order(306);
    $invoice=mapper_invoice(306);
    $invoice->expires_at='2026-02-30 01:00:00';
    $result=SF_Crypto_Pay_Domain_Mapper::to_core_payment($order,$invoice);
    $t->true(is_wp_error($result));
    $t->same('sf_crypto_invoice_expiry_invalid',$result->get_error_code());
});
exit($s->finish());
