<?php
require_once dirname(__DIR__) . '/regression/bootstrap.php';

if (!function_exists('get_current_blog_id')) {
    function get_current_blog_id() { return 1; }
}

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
        public function is_paid() { return $this->paid; }
        public function get_meta($key, $single = true) { return $this->meta[$key] ?? ''; }
        public function update_meta_data($key, $value): void { $this->meta[$key] = $value; }
        public function delete_meta_data($key): void { unset($this->meta[$key]); }
        public function add_order_note($note): void { $this->notes[] = (string) $note; }
        public function save(): void { $this->saveCount++; }
        public function payment_complete($transactionId = ''): void {
            $this->paymentCompleteCount++;
            $this->paid = true;
            $this->status = 'processing';
            $this->meta['_transaction_id'] = (string) $transactionId;
        }
    }
}

$GLOBALS['settlement_orders'] = array();
if (!function_exists('wc_get_order')) {
    function wc_get_order($orderId) {
        return $GLOBALS['settlement_orders'][(int) $orderId] ?? false;
    }
}

final class SettlementWpdb {
    public string $prefix = 'wp_';
    public array $invoices = array();
    public array $transactions = array();
    public array $logs = array();
    public int $countQueryIndex = 0;
    public ?int $forcedShortCount = null;
    public ?int $forcedLongCount = null;
    public bool $failTransactionInsert = false;
    private int $nextTxId = 1;
    private int $nextLogId = 1;

    public function prepare($query, ...$args) {
        return array('query' => $query, 'args' => $args);
    }

    public function get_charset_collate() { return ''; }

    public function get_var($prepared) {
        $query = is_array($prepared) ? $prepared['query'] : (string) $prepared;
        if (str_contains($query, 'GET_LOCK')) return '1';
        if (str_contains($query, 'RELEASE_LOCK')) return '1';
        if (str_contains($query, 'COUNT(*)') && str_contains($query, 'sf_crypto_logs')) {
            $this->countQueryIndex++;
            if ($this->countQueryIndex % 2 === 1 && $this->forcedShortCount !== null) return $this->forcedShortCount;
            if ($this->countQueryIndex % 2 === 0 && $this->forcedLongCount !== null) return $this->forcedLongCount;
            $args = $prepared['args'] ?? array();
            $orderId = (int) ($args[0] ?? 0);
            $eventType = (string) ($args[1] ?? '');
            $since = strtotime((string) ($args[2] ?? '1970-01-01 00:00:00')) ?: 0;
            $count = 0;
            foreach ($this->logs as $row) {
                if ((int) ($row['order_id'] ?? 0) === $orderId
                    && (string) ($row['event_type'] ?? '') === $eventType
                    && (strtotime((string) ($row['created_at'] ?? '')) ?: 0) >= $since) {
                    $count++;
                }
            }
            return (string) $count;
        }
        return null;
    }

    public function get_row($prepared) {
        $query = is_array($prepared) ? $prepared['query'] : (string) $prepared;
        $args = is_array($prepared) ? ($prepared['args'] ?? array()) : array();

        if (str_contains($query, 'sf_crypto_invoices')) {
            if (str_contains($query, 'WHERE invoice_id = %s AND order_id = %d')) {
                $invoiceId = (string) ($args[0] ?? '');
                $orderId = (int) ($args[1] ?? 0);
                $row = $this->invoices[$invoiceId] ?? null;
                return $row && (int) $row->order_id === $orderId ? clone $row : null;
            }
            if (str_contains($query, 'WHERE tx_hash = %s AND order_id <> %d')) {
                $tx = strtolower((string) ($args[0] ?? ''));
                $orderId = (int) ($args[1] ?? 0);
                foreach ($this->invoices as $row) {
                    if (strtolower((string) ($row->tx_hash ?? '')) === $tx && (int) $row->order_id !== $orderId) {
                        return (object) array('invoice_id' => $row->invoice_id, 'order_id' => $row->order_id, 'status' => $row->status);
                    }
                }
                return null;
            }
        }

        if (str_contains($query, 'sf_crypto_transactions')) {
            if (str_contains($query, 'WHERE tx_hash = %s AND order_id <> %d')) {
                $tx = strtolower((string) ($args[0] ?? ''));
                $orderId = (int) ($args[1] ?? 0);
                foreach ($this->transactions as $row) {
                    if (strtolower((string) $row['tx_hash']) === $tx && (int) $row['order_id'] !== $orderId) {
                        return (object) array('invoice_id' => $row['invoice_id'], 'order_id' => $row['order_id'], 'status' => $row['status']);
                    }
                }
                return null;
            }
            if (str_contains($query, 'WHERE chain_code = %s AND tx_hash = %s')) {
                $chain = (string) ($args[0] ?? '');
                $tx = strtolower((string) ($args[1] ?? ''));
                foreach ($this->transactions as $row) {
                    if ((string) $row['chain_code'] === $chain && strtolower((string) $row['tx_hash']) === $tx) {
                        return (object) $row;
                    }
                }
                return null;
            }
        }

        return null;
    }

    public function insert($table, $data) {
        if (str_ends_with($table, 'sf_crypto_logs')) {
            $data['id'] = $this->nextLogId++;
            $this->logs[] = $data;
            return 1;
        }
        if (str_ends_with($table, 'sf_crypto_transactions')) {
            if ($this->failTransactionInsert) return false;
            foreach ($this->transactions as $row) {
                if ((string) $row['chain_code'] === (string) $data['chain_code']
                    && strtolower((string) $row['tx_hash']) === strtolower((string) $data['tx_hash'])) {
                    return false;
                }
            }
            $data['id'] = $this->nextTxId++;
            $this->transactions[] = $data;
            return 1;
        }
        return false;
    }

    public function update($table, $data, $where) {
        if (!str_ends_with($table, 'sf_crypto_invoices')) return false;
        $invoiceId = (string) ($where['invoice_id'] ?? '');
        if (!isset($this->invoices[$invoiceId])) return false;
        foreach ($data as $key => $value) {
            $this->invoices[$invoiceId]->{$key} = $value;
        }
        return 1;
    }
}

final class SettlementSuite {
    private int $passed = 0;
    private int $failed = 0;
    public function run(string $name, callable $fn): void {
        try {
            settlement_reset();
            $fn($this);
            $this->passed++;
            echo "PASS  {$name}\n";
        } catch (Throwable $e) {
            $this->failed++;
            echo "FAIL  {$name}\n      {$e->getMessage()}\n";
        }
    }
    public function same($expected, $actual, string $message = ''): void {
        if ($expected !== $actual) throw new RuntimeException(($message ? $message . ' — ' : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
    public function true($actual, string $message = ''): void { $this->same(true, $actual, $message); }
    public function wpErrorCode($actual, string $code): void { if (!is_wp_error($actual)) throw new RuntimeException('expected WP_Error'); $this->same($code, $actual->get_error_code()); }
    public function finish(): int { echo "\n{$this->passed} passed, {$this->failed} failed\n"; return $this->failed ? 1 : 0; }
}

function settlement_reset(): void {
    global $wpdb;
    sf_test_reset_environment();
    $wpdb = new SettlementWpdb();
    $GLOBALS['settlement_orders'] = array();
}

function settlement_invoice(int $orderId, string $status = 'waiting_payment', string $tx = '', string $chain = 'TRON'): object {
    return (object) array(
        'id' => $orderId,
        'invoice_id' => 'inv_' . $orderId . '_fixture',
        'order_id' => $orderId,
        'chain_code' => $chain,
        'token_code' => 'USDT',
        'fiat_currency' => 'USD',
        'fiat_amount' => '12.500000',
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
        'updated_at' => '2026-09-20 00:00:00',
    );
}

function settlement_add(int $orderId, ?object $invoice = null): array {
    global $wpdb;
    $order = new WC_Order($orderId);
    $invoice = $invoice ?: settlement_invoice($orderId);
    $GLOBALS['settlement_orders'][$orderId] = $order;
    $wpdb->invoices[$invoice->invoice_id] = $invoice;
    return array($order, $invoice);
}

function settlement_event(array $resultOverride = array()): array {
    return array(
        'event_name' => 'Transfer',
        'contract_address' => '41a614f803b6fd780986a42c78ec9c7f77e6ded13c',
        'result' => array_merge(array(
            'from' => '411111111111111111111111111111111111111111',
            'to' => '412222222222222222222222222222222222222222',
            'value' => '12500000',
        ), $resultOverride),
        'block_number' => 76543210,
        'block_timestamp' => strtotime('2026-09-20 00:10:00 UTC') * 1000,
    );
}

$s = new SettlementSuite();

$s->run('verified payment settles once and persists transaction + invoice state', function ($t) {
    global $wpdb;
    [$order, $invoice] = settlement_add(201);
    $tx = str_repeat('a', 64);
    $GLOBALS['sf_test_remote_get_queue'][] = sf_test_http_json(array('data' => array(settlement_event())));

    $result = SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, $tx);

    $t->true($result['ok']);
    $t->same('payment_confirmed', $result['code']);
    $t->same('core', SF_Crypto_Pay_Core_Bridge::last_backend(), 'Woo settlement path must use platform-neutral Core verifier');
    $t->same('core_application', SF_Crypto_Pay_Core_Application::last_backend(), 'Woo settlement path must use the common PaymentApplicationService');
    $t->true($order->is_paid());
    $t->same(1, $order->paymentCompleteCount);
    $t->same($tx, $order->get_meta('_sf_crypto_tx_hash', true));
    $t->same('paid_confirmed', $order->get_meta('_sf_crypto_status', true));
    $t->same('paid_confirmed', $wpdb->invoices[$invoice->invoice_id]->status);
    $t->same($tx, $wpdb->invoices[$invoice->invoice_id]->tx_hash);
    $t->same(1, count($wpdb->transactions));
    $t->same($tx, $wpdb->transactions[0]['tx_hash']);
    $t->same(1, count(array_filter($order->notes, fn($n) => str_contains($n, 'automatically verified'))));
});

$s->run('exact retry after success is fast idempotent and never calls payment_complete twice', function ($t) {
    global $wpdb;
    [$order, $invoice] = settlement_add(202);
    $tx = str_repeat('b', 64);
    $GLOBALS['sf_test_remote_get_queue'][] = sf_test_http_json(array('data' => array(settlement_event())));
    $first = SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, $tx);
    $t->true($first['ok']);
    $freshInvoice = clone $wpdb->invoices[$invoice->invoice_id];
    $getQueueBefore = count($GLOBALS['sf_test_remote_get_queue']);
    $second = SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $freshInvoice, $tx);
    $t->true($second['ok']);
    $t->same('payment_already_confirmed', $second['code']);
    $t->same(1, $order->paymentCompleteCount);
    $t->same(1, count($wpdb->transactions));
    $t->same($getQueueBefore, count($GLOBALS['sf_test_remote_get_queue']));
});

$s->run('transaction already used by another order is rejected before provider call', function ($t) {
    global $wpdb;
    [$order, $invoice] = settlement_add(203);
    $tx = str_repeat('c', 64);
    $wpdb->transactions[] = array(
        'id' => 1, 'invoice_id' => 'inv_old', 'order_id' => 999, 'chain_code' => 'TRON', 'token_code' => 'USDT',
        'tx_hash' => $tx, 'status' => 'verified'
    );
    $result = SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, $tx);
    $t->same(false, $result['ok']);
    $t->same('duplicate_tx', $result['code']);
    $t->same('verification_failed', $wpdb->invoices[$invoice->invoice_id]->status);
    $t->same('DUPLICATE_TX', $order->get_meta('_sf_crypto_reject_code', true));
    $t->same(0, $order->paymentCompleteCount);
    $t->same(0, count($GLOBALS['sf_test_remote_get_queue']));
});

$s->run('deterministic receiver mismatch persists failure but does not pay order', function ($t) {
    global $wpdb;
    [$order, $invoice] = settlement_add(204);
    $tx = str_repeat('d', 64);
    $GLOBALS['sf_test_remote_get_queue'][] = sf_test_http_json(array('data' => array(settlement_event(array('to' => '413333333333333333333333333333333333333333')))));
    $result = SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, $tx);
    $t->same(false, $result['ok']);
    $t->same('receiver_mismatch', $result['code']);
    $t->same('verification_failed', $wpdb->invoices[$invoice->invoice_id]->status);
    $t->same('RECEIVER_MISMATCH', $order->get_meta('_sf_crypto_reject_code', true));
    $t->same(0, $order->paymentCompleteCount);
    $t->same(1, count(array_filter($order->notes, fn($n) => str_contains($n, 'RECEIVER_MISMATCH'))));
});

$s->run('provider timeout leaves invoice unchanged for safe retry', function ($t) {
    global $wpdb;
    [$order, $invoice] = settlement_add(205);
    $tx = str_repeat('e', 64);
    $GLOBALS['sf_test_remote_get_queue'][] = new WP_Error('timeout', 'fixture timeout');
    $result = SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, $tx);
    $t->same(false, $result['ok']);
    $t->same('tron_api_error', $result['code']);
    $t->same(true, $result['retryable']);
    $t->same('waiting_payment', $wpdb->invoices[$invoice->invoice_id]->status);
    $t->same(0, count($order->notes));
    $t->same(0, $order->paymentCompleteCount);
});

$s->run('invoice network mismatch fails closed into manual review before provider call', function ($t) {
    global $wpdb;
    [$order, $invoice] = settlement_add(206, settlement_invoice(206, 'waiting_payment', '', 'TRON_NILE'));
    $tx = str_repeat('f', 64);
    $result = SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, $tx);
    $t->same(false, $result['ok']);
    $t->same('manual_review', $result['code']);
    $t->same('manual_review', $wpdb->invoices[$invoice->invoice_id]->status);
    $t->same('MANUAL_REVIEW', $order->get_meta('_sf_crypto_status', true) === 'manual_review' ? 'MANUAL_REVIEW' : '');
    $t->same(0, count($GLOBALS['sf_test_remote_get_queue']));
});

$s->run('interrupted paid_confirmed invoice can resume exact settlement once', function ($t) {
    global $wpdb;
    $tx = str_repeat('1', 64);
    [$order, $invoice] = settlement_add(207, settlement_invoice(207, 'paid_confirmed', $tx));
    $result = SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, $tx);
    $t->true($result['ok']);
    $t->same('payment_confirmed', $result['code']);
    $t->true($order->is_paid());
    $t->same(1, $order->paymentCompleteCount);
    $t->same($tx, $order->get_meta('_sf_crypto_tx_hash', true));
    $t->same(1, count($wpdb->transactions));
});

$s->run('Core persistence failure fails closed without replaying the legacy verifier path', function ($t) {
    global $wpdb;
    [$order, $invoice] = settlement_add(209);
    $tx = str_repeat('3', 64);
    $wpdb->failTransactionInsert = true;
    $GLOBALS['sf_test_remote_get_queue'][] = sf_test_http_json(array('data' => array(settlement_event())));

    $result = SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, $tx);

    $t->same(false, $result['ok']);
    $t->same('manual_review', $result['code']);
    $t->same('manual_review', $wpdb->invoices[$invoice->invoice_id]->status);
    $t->same(0, $order->paymentCompleteCount);
    $t->same(0, count($GLOBALS['sf_test_remote_get_queue']), 'provider response must be consumed exactly once');
    $t->same('core_application_error', SF_Crypto_Pay_Core_Application::last_backend());
});

$s->run('rate limit blocks provider call and payment mutation', function ($t) {
    global $wpdb;
    [$order, $invoice] = settlement_add(208);
    $wpdb->forcedShortCount = SF_Crypto_Pay_Payment_Service::RATE_SHORT_LIMIT;
    $wpdb->forcedLongCount = 0;
    $result = SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, str_repeat('2', 64));
    $t->wpErrorCode($result, 'rate_limited');
    $t->same('waiting_payment', $wpdb->invoices[$invoice->invoice_id]->status);
    $t->same(0, $order->paymentCompleteCount);
    $t->same(0, count($GLOBALS['sf_test_remote_get_queue']));
});

$s->run('legacy tx_submitted row can deterministically reject and leave migration state safely', function ($t) {
    global $wpdb;
    $oldTx = str_repeat('4', 64);
    [$order, $invoice] = settlement_add(210, settlement_invoice(210, 'tx_submitted', $oldTx));
    $submittedTx = str_repeat('5', 64);
    $GLOBALS['sf_test_remote_get_queue'][] = sf_test_http_json(array('data' => array(settlement_event(array(
        'to' => '413333333333333333333333333333333333333333'
    )))));

    $result = SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, $submittedTx);

    $t->same(false, $result['ok']);
    $t->same('receiver_mismatch', $result['code']);
    $t->same('verification_failed', $wpdb->invoices[$invoice->invoice_id]->status);
    $t->same('RECEIVER_MISMATCH', $order->get_meta('_sf_crypto_reject_code', true));
    $t->same(0, $order->paymentCompleteCount);
});


// Issue #6 — Woo/Core settlement negative scenarios in in-memory disposable
// Nile/Shasta fixtures. These callbacks never contact TronGrid. A synthetic
// provider response MUST NOT be counted as real on-chain acceptance.
function settlement_testnet_settings(string $mode, string $contract): string {
    $api = $mode === 'nile'
        ? 'https://nile.trongrid.io'
        : 'https://api.shasta.trongrid.io';
    $settings = get_option('woocommerce_spatial_flow_crypto_settings', array());
    $settings['enabled'] = 'yes';
    $settings['sandbox_mode'] = 'no';
    $settings['tron_network_mode'] = $mode;
    $settings['trongrid_api_base'] = $api;
    $settings[$mode . '_usdt_contract'] = $contract;
    update_option('woocommerce_spatial_flow_crypto_settings', $settings);
    return $api;
}

$settlementTestnets = array(
    'nile' => array(
        'chain' => 'TRON_NILE',
        'contract' => 'TXYZopYRdj2D9XRtbG411XZZ3kM5VkAeBf',
        'other' => 'TG3XXyExBkPp9nzdajDZsozEu4BkaSJozs',
        'mode_other' => 'shasta',
    ),
    'shasta' => array(
        'chain' => 'TRON_SHASTA',
        'contract' => 'TG3XXyExBkPp9nzdajDZsozEu4BkaSJozs',
        'other' => 'TXYZopYRdj2D9XRtbG411XZZ3kM5VkAeBf',
        'mode_other' => 'nile',
    ),
);
foreach ($settlementTestnets as $mode => $config) {
    $s->run("$mode refuses a different configured network before provider access", function ($t) use ($mode, $config) {
        global $wpdb;
        settlement_testnet_settings($config['mode_other'], $config['other']);
        [$order, $invoice] = settlement_add(300, settlement_invoice(300, 'waiting_payment', '', $config['chain']));
        $result = SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, str_repeat('a', 64));
        $t->same(false, $result['ok']);
        $t->same('manual_review', $result['code']);
        $t->same('manual_review', $wpdb->invoices[$invoice->invoice_id]->status);
        $t->same(0, $order->paymentCompleteCount);
        $t->same(0, count($wpdb->transactions));
        $t->same(0, count($GLOBALS['sf_test_remote_get_queue']));
        $t->same(0, count($GLOBALS['sf_test_remote_post_queue']));
    });
    $s->run("$mode refuses the other testnet contract in a confirmed event", function ($t) use ($mode, $config) {
        global $wpdb;
        $api = settlement_testnet_settings($mode, $config['contract']);
        [$order, $invoice] = settlement_add(301, settlement_invoice(301, 'waiting_payment', '', $config['chain']));
        $calls = 0;
        $GLOBALS['sf_test_remote_get_queue'][] = static function ($url) use ($api, $config, &$calls) {
            if (!str_starts_with((string) $url, $api . '/v1/transactions/')) {
                throw new RuntimeException('Provider origin drift in testnet verification');
            }
            $calls++;
            $event = settlement_event();
            $event['contract_address'] = $config['other'];
            return sf_test_http_json(array('data' => array($event)));
        };
        $result = SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, str_repeat('b', 64));
        $t->same(false, $result['ok']);
        $t->same('wrong_token', $result['code']);
        $t->same('verification_failed', $wpdb->invoices[$invoice->invoice_id]->status);
        $t->same(1, $calls, 'Core must query ONLY the selected testnet provider');
        $t->same(0, $order->paymentCompleteCount);
        $t->same(0, count($wpdb->transactions));
    });
    $s->run("$mode refuses an incorrect on-chain receiving address", function ($t) use ($mode, $config) {
        global $wpdb;
        settlement_testnet_settings($mode, $config['contract']);
        [$order, $invoice] = settlement_add(302, settlement_invoice(302, 'waiting_payment', '', $config['chain']));
        $event = settlement_event(array('to' => '413333333333333333333333333333333333333333'));
        $event['contract_address'] = $config['contract'];
        $GLOBALS['sf_test_remote_get_queue'][] = sf_test_http_json(array('data' => array($event)));
        $result = SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, str_repeat('c', 64));
        $t->same(false, $result['ok']);
        $t->same('receiver_mismatch', $result['code']);
        $t->same('verification_failed', $wpdb->invoices[$invoice->invoice_id]->status);
        $t->same(0, $order->paymentCompleteCount);
        $t->same(0, count($wpdb->transactions));
    });
    $s->run("$mode refuses transfer whose on-chain time predates its invoice", function ($t) use ($mode, $config) {
        global $wpdb;
        settlement_testnet_settings($mode, $config['contract']);
        [$order, $invoice] = settlement_add(303, settlement_invoice(303, 'waiting_payment', '', $config['chain']));
        $event = settlement_event();
        $event['contract_address'] = $config['contract'];
        $event['block_timestamp'] = strtotime('2026-09-19 23:00:00 UTC') * 1000;
        $GLOBALS['sf_test_remote_get_queue'][] = sf_test_http_json(array('data' => array($event)));
        $result = SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, str_repeat('d', 64));
        $t->same(false, $result['ok']);
        $t->same('old_transaction', $result['code']);
        $t->same('verification_failed', $wpdb->invoices[$invoice->invoice_id]->status);
        $t->same(0, $order->paymentCompleteCount);
        $t->same(0, count($wpdb->transactions));
    });
    $s->run("$mode provider outage remains retryable without touching invoice or ledger", function ($t) use ($mode, $config) {
        global $wpdb;
        settlement_testnet_settings($mode, $config['contract']);
        [$order, $invoice] = settlement_add(304, settlement_invoice(304, 'waiting_payment', '', $config['chain']));
        $GLOBALS['sf_test_remote_get_queue'][] = new WP_Error('timeout', 'synthetic provider outage');
        $result = SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, str_repeat('e', 64));
        $t->same(false, $result['ok']);
        $t->same('tron_api_error', $result['code']);
        $t->same(true, $result['retryable']);
        $t->same('waiting_payment', $wpdb->invoices[$invoice->invoice_id]->status);
        $t->same('', $wpdb->invoices[$invoice->invoice_id]->tx_hash);
        $t->same(0, $order->paymentCompleteCount);
        $t->same(0, count($wpdb->transactions));
    });
    $s->run("$mode other-network hash with no proof on current provider cannot settle", function ($t) use ($mode, $config) {
        global $wpdb;
        $api = settlement_testnet_settings($mode, $config['contract']);
        [$order, $invoice] = settlement_add(305, settlement_invoice(305, 'waiting_payment', '', $config['chain']));
        $calls = 0;
        $GLOBALS['sf_test_remote_get_queue'][] = static function ($url) use ($api, &$calls) {
            if (!str_starts_with((string) $url, $api . '/v1/transactions/')) {
                throw new RuntimeException('Cross-network verification origin mismatch');
            }
            $calls++;
            return sf_test_http_json(array('data' => array()));
        };
        // A hash is not proof of payment without a matching confirmed event
        // or transaction-info receipt ON THE CONFIGURED NETWORK.
        $GLOBALS['sf_test_remote_post_queue'][] = sf_test_http_json(array());
        $result = SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, str_repeat('f', 64));
        $t->same(false, $result['ok']);
        $t->same('tx_not_found_or_unconfirmed', $result['code']);
        $t->same(true, $result['retryable']);
        $t->same(1, $calls);
        $t->same('waiting_payment', $wpdb->invoices[$invoice->invoice_id]->status);
        $t->same(0, $order->paymentCompleteCount);
        $t->same(0, count($wpdb->transactions));
    });
    $s->run("$mode duplicate transaction of another order fails before API", function ($t) use ($mode, $config) {
        global $wpdb;
        settlement_testnet_settings($mode, $config['contract']);
        [$order, $invoice] = settlement_add(306, settlement_invoice(306, 'waiting_payment', '', $config['chain']));
        $hash = str_repeat('1', 64);
        $wpdb->transactions[] = array(
            'id' => 1, 'invoice_id' => 'already_claimed_other_order',
            'order_id' => 999, 'chain_code' => $config['chain'],
            'token_code' => 'USDT', 'tx_hash' => $hash, 'status' => 'verified',
        );
        $result = SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, $hash);
        $t->same(false, $result['ok']);
        $t->same('duplicate_tx', $result['code']);
        $t->same('verification_failed', $wpdb->invoices[$invoice->invoice_id]->status);
        $t->same(1, count($wpdb->transactions), 'Existing owner must remain sole ledger claimant');
        $t->same(0, $order->paymentCompleteCount);
        $t->same(0, count($GLOBALS['sf_test_remote_get_queue']));
        $t->same(0, count($GLOBALS['sf_test_remote_post_queue']));
    });
}

exit($s->finish());
