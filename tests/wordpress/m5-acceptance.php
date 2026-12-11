<?php
/**
 * Plugin Name: Crypto Payment Core M5 Acceptance Harness
 * Description: Disposable real WordPress + WooCommerce compatibility checks for the M5 adapter.
 * Version: 0.1.0
 */

if (!defined('ABSPATH')) {
    exit;
}

final class CPC_M5_Woo_Acceptance {
    private static array $results = array();
    private static string $httpMode = 'none';
    private static int $httpCalls = 0;
    private static string $receiver = '412222222222222222222222222222222222222222';
    private static string $wrongReceiver = '413333333333333333333333333333333333333333';

    public static function bootstrap(): void {
        add_filter('pre_http_request', array(__CLASS__, 'interceptHttp'), 10, 3);
    }

    public static function run(): array {
        self::$results = array();
        self::$httpMode = 'none';
        self::$httpCalls = 0;

        self::assertTrue(class_exists('WooCommerce'), 'WooCommerce must be active');
        self::assertTrue(class_exists('WC_Order'), 'WC_Order must be available');
        self::assertTrue(class_exists('SF_Crypto_Pay_Payment_Service'), 'M5 payment service must be active');
        self::assertTrue(class_exists('SF_Crypto_Pay_Core_Application'), 'M5 Core application adapter must be active');
        self::assertTrue(SF_Crypto_Pay_Core_Application::available(), 'bundled Crypto Payment Core must be available');

        update_option('woocommerce_spatial_flow_crypto_settings', array(
            'enabled' => 'yes',
            'tron_network_mode' => 'mainnet',
            'receiver_address' => self::$receiver,
            'trongrid_api_base' => 'https://api.trongrid.io',
            'trongrid_api_key' => '',
            'expiry_minutes' => '30',
            'project2_workspace_enabled' => 'yes',
        ));

        // Ensure the imported V0.3.0 schema exists even when this harness is
        // invoked after a snapshot/restore rather than a fresh activation.
        sf_crypto_pay_activate();

        self::caseRun('waiting_payment legacy row is reused without replacement', array(__CLASS__, 'caseWaitingReuse'));
        self::caseRun('context-bound verification_failed row can retry to confirmed', array(__CLASS__, 'caseFailedRetrySuccess'));
        self::caseRun('context-bound tx_submitted row can deterministically reject', array(__CLASS__, 'caseTxSubmittedReject'));
        self::caseRun('historical unpaid rows without creation context fail closed without backfill', array(__CLASS__, 'caseMissingCreationContext'));
        self::caseRun('paid_confirmed legacy row resumes Woo settlement and backfills ledger', array(__CLASS__, 'casePaidConfirmedRecovery'));
        self::caseRun('invoice-only transaction reference blocks reuse on another order', array(__CLASS__, 'caseInvoiceDuplicate'));
        self::caseRun('manual_review legacy row does not call provider', array(__CLASS__, 'caseManualReviewNoProvider'));
        self::caseRun('cancelled legacy row is replaced by a new Core invoice', array(__CLASS__, 'caseCancelledReplacement'));
        self::caseRun('legacy network drift fails closed before provider call', array(__CLASS__, 'caseNetworkDrift'));
        self::caseRun('exact post-success retry is provider-idempotent', array(__CLASS__, 'caseExactRetry'));

        $failed = array_values(array_filter(self::$results, static fn(array $r): bool => !$r['ok']));
        return array(
            'ok' => count($failed) === 0,
            'passed' => count(self::$results) - count($failed),
            'failed' => count($failed),
            'results' => self::$results,
        );
    }

    public static function interceptHttp($preempt, $args, $url) {
        if (!str_contains((string) $url, 'trongrid')) {
            return $preempt;
        }

        self::$httpCalls++;
        if ('timeout' === self::$httpMode) {
            return new WP_Error('m5_fixture_timeout', 'M5 fixture timeout');
        }

        if (str_contains((string) $url, '/v1/transactions/') && str_contains((string) $url, '/events')) {
            $to = 'receiver_mismatch' === self::$httpMode ? self::$wrongReceiver : self::$receiver;
            $event = array(
                'event_name' => 'Transfer',
                'contract_address' => '41a614f803b6fd780986a42c78ec9c7f77e6ded13c',
                'result' => array(
                    'from' => '411111111111111111111111111111111111111111',
                    'to' => $to,
                    'value' => '12500000',
                ),
                'block_number' => 76543210,
                'block_timestamp' => time() * 1000,
            );
            return self::httpResponse(array('data' => array($event)));
        }

        if (str_contains((string) $url, '/wallet/gettransactioninfobyid')) {
            return self::httpResponse(array());
        }

        return $preempt;
    }

    private static function caseRun(string $name, callable $case): void {
        try {
            self::$httpMode = 'none';
            self::$httpCalls = 0;
            $case();
            self::$results[] = array('name' => $name, 'ok' => true);
        } catch (Throwable $e) {
            self::$results[] = array('name' => $name, 'ok' => false, 'error' => $e->getMessage());
        }
    }

    private static function caseWaitingReuse(): void {
        $order = self::order();
        $invoice = self::insertLegacyInvoice($order, 'waiting_payment');
        self::seedLegacyMeta($order, $invoice);

        $result = SF_Crypto_Pay_Invoice_Service::create_or_reuse($order);
        self::assertNotWpError($result);
        self::assertSame(false, (bool) $result['created'], 'existing waiting invoice must be reused');
        self::assertSame($invoice->invoice_id, $result['invoice']->invoice_id, 'invoice id must remain stable');
        self::assertSame(1, self::invoiceCount($order->get_id()), 'no replacement invoice may be created');
    }

    private static function caseFailedRetrySuccess(): void {
        $order = self::order();
        $invoice = self::currentInvoice($order, 'verification_failed');
        $order->update_meta_data('_sf_crypto_reject_code', 'RECEIVER_MISMATCH');
        $order->update_meta_data('_sf_crypto_reject_reason', 'legacy failure fixture');
        $order->save();

        self::$httpMode = 'success';
        $tx = self::tx('a');
        $result = SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, $tx);
        self::assertNotWpError($result);
        self::assertSame(true, (bool) $result['ok'], 'retry should confirm');
        self::assertSame('payment_confirmed', $result['code'], 'retry result code');
        $fresh = wc_get_order($order->get_id());
        self::assertTrue($fresh->is_paid(), 'Woo order must become paid');
        self::assertSame('', (string) $fresh->get_meta('_sf_crypto_reject_code', true), 'legacy reject code must clear');
        self::assertSame(1, self::transactionCount($tx), 'transaction ledger must contain exactly one claim');
    }

    private static function caseTxSubmittedReject(): void {
        $order = self::order();
        $legacyTx = self::tx('b');
        $invoice = self::currentInvoice($order, 'tx_submitted', $legacyTx);

        self::$httpMode = 'receiver_mismatch';
        $submitted = self::tx('c');
        $result = SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, $submitted);
        self::assertNotWpError($result);
        self::assertSame(false, (bool) $result['ok'], 'mismatch must reject');
        self::assertSame('receiver_mismatch', $result['code'], 'legacy tx_submitted must retain deterministic rejection semantics');
        $freshInvoice = SF_Crypto_Pay_Invoice_Service::get_invoice($invoice->invoice_id, $order->get_id());
        self::assertSame('verification_failed', $freshInvoice->status, 'legacy transient status must exit safely');
    }

    private static function casePaidConfirmedRecovery(): void {
        $order = self::order();
        $tx = self::tx('d');
        $invoice = self::insertLegacyInvoice($order, 'paid_confirmed', $tx, '12500000');
        self::seedLegacyMeta($order, $invoice);
        self::$httpMode = 'success';

        $before = self::$httpCalls;
        $result = SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, $tx);
        self::assertNotWpError($result);
        self::assertSame(true, (bool) $result['ok'], 'recovery must complete');
        self::assertTrue(wc_get_order($order->get_id())->is_paid(), 'recovery must finish Woo order');
        self::assertSame($before, self::$httpCalls, 'paid_confirmed recovery must not re-query provider');
        self::assertSame(1, self::transactionCount($tx), 'recovery must backfill transaction ledger');
    }

    private static function caseInvoiceDuplicate(): void {
        $firstOrder = self::order();
        $tx = self::tx('e');
        $firstInvoice = self::insertLegacyInvoice($firstOrder, 'paid_confirmed', $tx, '12500000');
        self::seedLegacyMeta($firstOrder, $firstInvoice);

        $secondOrder = self::order();
        $secondInvoice = self::currentInvoice($secondOrder);
        self::$httpMode = 'success';
        $before = self::$httpCalls;

        $result = SF_Crypto_Pay_Payment_Service::verify_and_settle($secondOrder, $secondInvoice, $tx);
        self::assertNotWpError($result);
        self::assertSame(false, (bool) $result['ok'], 'duplicate must reject');
        self::assertSame('duplicate_tx', $result['code'], 'duplicate result code');
        self::assertSame($before, self::$httpCalls, 'invoice duplicate must be caught before provider I/O');
    }

    private static function caseManualReviewNoProvider(): void {
        $order = self::order();
        $invoice = self::insertLegacyInvoice($order, 'manual_review');
        self::seedLegacyMeta($order, $invoice);
        self::$httpMode = 'success';
        $before = self::$httpCalls;

        $result = SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, self::tx('f'));
        self::assertTrue(is_wp_error($result), 'manual review must remain blocked');
        self::assertSame('manual_review', $result->get_error_code(), 'manual review result code');
        self::assertSame($before, self::$httpCalls, 'manual review must not call provider');
    }

    private static function caseCancelledReplacement(): void {
        $order = self::order();
        $old = self::insertLegacyInvoice($order, 'cancelled');
        self::seedLegacyMeta($order, $old);
        $result = SF_Crypto_Pay_Invoice_Service::create_or_reuse($order);
        self::assertNotWpError($result);
        self::assertSame(true, (bool) $result['created'], 'cancelled invoice must be replaceable');
        self::assertTrue($old->invoice_id !== $result['invoice']->invoice_id, 'replacement invoice id must differ');
        self::assertSame(2, self::invoiceCount($order->get_id()), 'old cancelled row must be preserved and new row appended');
    }

    private static function caseNetworkDrift(): void {
        $order = self::order();
        $invoice = self::insertLegacyInvoice($order, 'waiting_payment', '', '0', 'TRON_NILE');
        self::seedLegacyMeta($order, $invoice);
        self::$httpMode = 'success';
        $before = self::$httpCalls;

        $result = SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, self::tx('1'));
        self::assertNotWpError($result);
        self::assertSame(false, (bool) $result['ok'], 'network drift must not settle');
        self::assertSame('manual_review', $result['code'], 'network drift must fail closed');
        self::assertSame($before, self::$httpCalls, 'network drift must be rejected before provider I/O');
    }

    private static function caseExactRetry(): void {
        $order = self::order();
        $invoice = self::currentInvoice($order);
        self::$httpMode = 'success';
        $tx = self::tx('2');

        $first = SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, $tx);
        self::assertNotWpError($first);
        self::assertSame(true, (bool) $first['ok'], 'first settlement must succeed');
        $calls = self::$httpCalls;
        $freshInvoice = SF_Crypto_Pay_Invoice_Service::get_invoice($invoice->invoice_id, $order->get_id());
        $second = SF_Crypto_Pay_Payment_Service::verify_and_settle(wc_get_order($order->get_id()), $freshInvoice, $tx);
        self::assertNotWpError($second);
        self::assertSame(true, (bool) $second['ok'], 'exact retry must succeed idempotently');
        self::assertSame('payment_already_confirmed', $second['code'], 'exact retry result code');
        self::assertSame($calls, self::$httpCalls, 'exact retry must not call provider twice');
        self::assertSame(1, self::transactionCount($tx), 'exact retry must not duplicate ledger row');
    }

    private static function caseMissingCreationContext(): void {
        foreach (array('waiting_payment', 'verification_failed', 'tx_submitted') as $index => $status) {
            $order = self::order();
            $invoice = self::insertLegacyInvoice($order, $status);
            self::seedLegacyMeta($order, $invoice);
            self::assertSame('', $order->get_meta('_sf_crypto_invoice_context_v1', true), 'legacy fixture must have no snapshot');
            self::$httpMode = 'success';
            $calls = self::$httpCalls;
            $tx = self::tx((string) ($index + 3));
            $result = SF_Crypto_Pay_Payment_Service::verify_and_settle($order, $invoice, $tx);
            self::assertNotWpError($result);
            self::assertSame(false, (bool) $result['ok'], 'legacy unpaid invoice must not auto-settle');
            self::assertSame('manual_review', $result['code'], 'missing original context requires review');
            self::assertSame($calls, self::$httpCalls, 'missing snapshot must stop before provider I/O');
            self::assertSame(0, self::transactionCount($tx), 'missing snapshot must not claim a transaction');
            self::assertSame(false, wc_get_order($order->get_id())->is_paid(), 'legacy order must remain unpaid');
            self::assertSame('', wc_get_order($order->get_id())->get_meta('_sf_crypto_invoice_context_v1', true), 'current settings must not backfill historical context');
            $fresh = SF_Crypto_Pay_Invoice_Service::get_invoice($invoice->invoice_id, $order->get_id());
            self::assertSame($invoice->invoice_id, $fresh->invoice_id, 'historical invoice identity must survive');
            self::assertSame($invoice->created_at, $fresh->created_at, 'review must preserve historical creation time');
            self::assertSame($invoice->expires_at, $fresh->expires_at, 'review must not renew historical expiry');
            self::assertSame(1, self::invoiceCount($order->get_id()), 'review must not replace historical invoice');
        }
    }

    private static function currentInvoice(WC_Order &$order, string $status = 'waiting_payment', string $tx = ''): object {
        global $wpdb;
        // Positive verification fixtures must capture context through the real
        // current creation API, never backfill a historical pending invoice.
        $result = SF_Crypto_Pay_Invoice_Service::create_or_reuse($order);
        self::assertNotWpError($result);
        self::assertSame(true, (bool) $result['created'], 'current fixture must create a new invoice');
        $invoice = $result['invoice'];
        // The creation service saves through its own freshly loaded WC_Order.
        $order = wc_get_order($order->get_id());
        $context = $order->get_meta('_sf_crypto_invoice_context_v1', true);
        self::assertTrue(is_array($context), 'current creation must persist security context');
        self::assertSame($invoice->invoice_id, $context['invoice_id'], 'creation snapshot must bind the actual invoice');
        if ('waiting_payment' !== $status || '' !== $tx) {
            $changed = $wpdb->update($wpdb->prefix . 'sf_crypto_invoices', array('status' => $status, 'tx_hash' => $tx),
                array('invoice_id' => $invoice->invoice_id, 'order_id' => $order->get_id()));
            self::assertSame(1, $changed, 'current synthetic retry fixture must update exactly one row');
            $invoice = SF_Crypto_Pay_Invoice_Service::get_invoice($invoice->invoice_id, $order->get_id());
        }
        self::seedLegacyMeta($order, $invoice);
        self::assertSame($context, $order->get_meta('_sf_crypto_invoice_context_v1', true), 'retry state must preserve original context');
        return $invoice;
    }

    private static function order(): WC_Order {
        $order = wc_create_order();
        if (is_wp_error($order)) {
            throw new RuntimeException($order->get_error_message());
        }
        $order->set_payment_method('spatial_flow_crypto');
        $order->set_status('on-hold');
        $order->set_currency('USD');
        $order->set_billing_email('m5-acceptance@example.test');
        $order->set_total(12.50);
        $order->save();
        return $order;
    }

    private static function insertLegacyInvoice(WC_Order $order, string $status, string $tx = '', string $paidRaw = '0', string $chain = 'TRON'): object {
        global $wpdb;
        $invoiceId = 'legacy_' . $order->get_id() . '_' . substr(wp_generate_password(8, false, false), 0, 8);
        $paidDecimal = '0' !== $paidRaw ? '12.500000' : '0';
        $now = gmdate('Y-m-d H:i:s', time() - 60);
        $table = $wpdb->prefix . 'sf_crypto_invoices';
        $ok = $wpdb->insert($table, array(
            'invoice_id' => $invoiceId,
            'order_id' => $order->get_id(),
            'chain_code' => $chain,
            'token_code' => 'USDT',
            'fiat_currency' => 'USD',
            'fiat_amount' => '12.50000000',
            'expected_amount_decimal' => '12.500000',
            'expected_amount_raw' => '12500000',
            'paid_amount_decimal' => $paidDecimal,
            'paid_amount_raw' => $paidRaw,
            'receiver_address' => self::$receiver,
            'status' => $status,
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 1800),
            'tx_hash' => '' !== $tx ? strtolower($tx) : null,
            'paid_at' => 'paid_confirmed' === $status ? $now : null,
            'confirmed_at' => 'paid_confirmed' === $status ? $now : null,
            'customer_email' => 'm5-acceptance@example.test',
            'created_at' => $now,
            'updated_at' => $now,
        ));
        if (false === $ok) {
            throw new RuntimeException('could not insert legacy invoice: ' . $wpdb->last_error);
        }
        $invoice = SF_Crypto_Pay_Invoice_Service::get_invoice($invoiceId, $order->get_id());
        if (!$invoice) {
            throw new RuntimeException('inserted legacy invoice could not be reloaded');
        }
        return $invoice;
    }

    private static function seedLegacyMeta(WC_Order $order, object $invoice): void {
        $order->update_meta_data('_sf_crypto_invoice_id', (string) $invoice->invoice_id);
        $order->update_meta_data('_sf_crypto_chain', (string) $invoice->chain_code);
        $order->update_meta_data('_sf_crypto_token', (string) $invoice->token_code);
        $order->update_meta_data('_sf_crypto_expected_amount', (string) $invoice->expected_amount_decimal);
        $order->update_meta_data('_sf_crypto_receiver_address', (string) $invoice->receiver_address);
        $order->update_meta_data('_sf_crypto_status', (string) $invoice->status);
        if (!empty($invoice->tx_hash)) {
            $order->update_meta_data('_sf_crypto_tx_hash', strtolower((string) $invoice->tx_hash));
        }
        if (!empty($invoice->paid_amount_decimal) && '0' !== (string) $invoice->paid_amount_decimal) {
            $order->update_meta_data('_sf_crypto_paid_amount', (string) $invoice->paid_amount_decimal);
        }
        $order->save();
    }

    private static function invoiceCount(int $orderId): int {
        global $wpdb;
        $table = $wpdb->prefix . 'sf_crypto_invoices';
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE order_id = %d", $orderId));
    }

    private static function transactionCount(string $tx): int {
        global $wpdb;
        $table = $wpdb->prefix . 'sf_crypto_transactions';
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE tx_hash = %s", strtolower($tx)));
    }

    private static function tx(string $hex): string {
        return str_repeat(strtolower($hex), 64);
    }

    private static function httpResponse(array $payload, int $status = 200): array {
        return array(
            'headers' => array('content-type' => 'application/json'),
            'body' => wp_json_encode($payload),
            'response' => array('code' => $status, 'message' => 'OK'),
            'cookies' => array(),
            'filename' => null,
        );
    }

    private static function assertNotWpError($value): void {
        if (is_wp_error($value)) {
            throw new RuntimeException($value->get_error_code() . ': ' . $value->get_error_message());
        }
    }

    private static function assertTrue(bool $value, string $message): void {
        if (!$value) {
            throw new RuntimeException($message);
        }
    }

    private static function assertSame($expected, $actual, string $message): void {
        if ($expected !== $actual) {
            throw new RuntimeException($message . ' — expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
        }
    }
}

CPC_M5_Woo_Acceptance::bootstrap();
