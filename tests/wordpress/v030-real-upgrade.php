<?php
/**
 * Plugin Name: CPC V0.3.0 Real Upgrade Acceptance
 * Description: Disposable acceptance fixture; never install in production.
 * Version: 0.1.0
 */
if (!defined('ABSPATH')) exit;

final class CPC_V030_Upgrade_Acceptance {
    private const SNAPSHOT = 'cpc_v030_real_upgrade_snapshot';
    private const RECEIVER = '412222222222222222222222222222222222222222';
    private const WRONG = '413333333333333333333333333333333333333333';
    private static string $mode = 'success';
    private static int $httpCalls = 0;
    // Historical V0.3.0 uses MySQL GET_LOCK/RELEASE_LOCK, which SQLite-based
    // WordPress Playground cannot execute. Preserve the original plugin bytes;
    // adapt those *two database calls only* for this single-process fixture.
    // This is not a concurrency or MySQL named-lock acceptance test.
    private static bool $emulateLegacyMysqlLocks = false;
    private static array $legacyLocks = [];

    public static function legacyMysqlLockSql($query) {
        if (!self::$emulateLegacyMysqlLocks) return $query;
        if (preg_match("/^\\s*SELECT\\s+GET_LOCK\\s*\\(\\s*'(?<key>sfcp:[a-f0-9]{40})'\\s*,\\s*\\d+\\s*\\)\\s*$/i", $query, $m)) {
            if (isset(self::$legacyLocks[$m['key']])) return 'SELECT 0';
            self::$legacyLocks[$m['key']] = true;
            return 'SELECT 1';
        }
        if (preg_match("/^\\s*SELECT\\s+RELEASE_LOCK\\s*\\(\\s*'(?<key>sfcp:[a-f0-9]{40})'\\s*\\)\\s*$/i", $query, $m)) {
            if (!isset(self::$legacyLocks[$m['key']])) return 'SELECT 0';
            unset(self::$legacyLocks[$m['key']]);
            return 'SELECT 1';
        }
        return $query;
    }

    public static function bootstrap(): void {
        add_filter('pre_http_request', [__CLASS__, 'httpFixture'], 10, 3);
        add_filter('query', [__CLASS__, 'legacyMysqlLockSql'], 10, 1);
    }

    public static function httpFixture($preempt, $args, $url) {
        if (strpos((string)$url, 'trongrid') === false) return $preempt;
        ++self::$httpCalls;
        if (strpos((string)$url, '/v1/transactions/') !== false && strpos((string)$url, '/events') !== false) {
            $event = [
                'event_name'=>'Transfer',
                'contract_address'=>'41a614f803b6fd780986a42c78ec9c7f77e6ded13c',
                'result'=>[
                    'from'=>'411111111111111111111111111111111111111111',
                    'to'=>self::$mode === 'receiver_mismatch' ? self::WRONG : self::RECEIVER,
                    'value'=>'12500000',
                ],
                'block_number'=>76543210,
                'block_timestamp'=>time()*1000,
            ];
            return self::httpResponse(['data'=>[$event]]);
        }
        if (strpos((string)$url, '/wallet/gettransactioninfobyid') !== false) {
            return self::httpResponse([]);
        }
        throw new RuntimeException('Unexpected TRON provider URL in acceptance test: '.$url);
    }

    public static function before(): array {
        self::$emulateLegacyMysqlLocks = true;
        self::check(class_exists('WooCommerce'), 'WooCommerce not loaded');
        self::check(class_exists('SF_Crypto_Pay_Invoice_Service'), 'V0.3.0 invoice service not loaded');
        self::check(!class_exists('SF_Crypto_Pay_Core_Application'), 'Core adapter unexpectedly present in V0.3.0 stage');
        self::check(!is_dir(SF_CRYPTO_PAY_DIR.'vendor/crypto-payment-core'), 'Core vendor directory unexpectedly present in V0.3.0');
        self::check(SF_CRYPTO_PAY_VERSION==='0.3.0', 'Unexpected historical version');
        sf_crypto_pay_activate();
        $settings=[
            'enabled'=>'yes',
            'tron_network_mode'=>'mainnet',
            'receiver_address'=>self::RECEIVER,
            'trongrid_api_base'=>'https://api.trongrid.io',
            'trongrid_api_key'=>'',
            'expiry_minutes'=>'45',
            'project2_workspace_enabled'=>'yes',
            'title'=>'Crypto Upgrade Test',
        ];
        update_option('woocommerce_spatial_flow_crypto_settings',$settings);
        $page=(int)get_option('sf_crypto_pay_page_id');
        $epoch=get_option(SF_CRYPTO_PAY_WORKSPACE_EPOCH_OPTION);
        self::check($page>0 && get_post_status($page)!==false,'Legacy crypto page missing');
        self::check($epoch!==false, 'Legacy workspace epoch missing');

        $waiting=self::createOldOrderInvoice();
        $failed=self::createOldOrderInvoice();
        $paid=self::createOldOrderInvoice();

        self::$mode='receiver_mismatch';
        $failTx=str_repeat('a',64);
        $failure=SF_Crypto_Pay_Payment_Service::verify_and_settle(
            $failed['order'],$failed['invoice'],$failTx
        );
        self::check(!is_wp_error($failure) && empty($failure['ok']) && $failure['code']==='receiver_mismatch',
            'Legacy provider rejection fixture failed: '.self::detail($failure));
        $failedInvoice=self::invoice($failed['invoice']->invoice_id,$failed['order']->get_id());
        self::check($failedInvoice->status==='verification_failed','Legacy failure was not persisted');

        self::$mode='success';
        $paidTx=str_repeat('b',64);
        $success=SF_Crypto_Pay_Payment_Service::verify_and_settle(
            $paid['order'],$paid['invoice'],$paidTx
        );
        self::check(!is_wp_error($success) && !empty($success['ok']),
            'Legacy real-chain success fixture failed: '.self::detail($success));
        self::check(wc_get_order($paid['order']->get_id())->is_paid(), 'Legacy Woo order not paid');
        self::check(self::transactionCount($paidTx)===1,'Legacy transaction claim missing');
        self::check(self::$httpCalls>=2,'Legacy verification did not call provider fixture');
        self::check(self::$legacyLocks===[], 'Legacy order-scoped locks not released after invoices and settlements');

        $snapshot=[
            'settings'=>$settings, 'page_id'=>$page, 'epoch'=>$epoch,
            'waiting'=>self::snapshotOrder($waiting),
            'failed'=>self::snapshotOrder($failed),
            'paid'=>self::snapshotOrder($paid),
            'failed_tx'=>$failTx,'paid_tx'=>$paidTx,
            'invoice_total'=>self::count('sf_crypto_invoices'),
            'transaction_total'=>self::count('sf_crypto_transactions'),
            'log_total'=>self::count('sf_crypto_logs'),
        ];
        self::check($snapshot['log_total']>0,'Legacy plugin did not produce logs');
        self::check(update_option(self::SNAPSHOT,$snapshot,false), 'Could not persist upgrade snapshot');
        return ['ok'=>true,'stage'=>'real-v030-before','orders'=>3,'legacy_invoices'=>$snapshot['invoice_total'],
            'legacy_transactions'=>$snapshot['transaction_total'],'legacy_logs'=>$snapshot['log_total']];
    }

    public static function after(): array {
        self::$emulateLegacyMysqlLocks = false;
        self::check(self::$legacyLocks===[], 'Legacy lock shim leaked a held lock');
        $s=get_option(self::SNAPSHOT);
        self::check(is_array($s),'V0.3.0 snapshot absent; fresh-database test forbidden');
        self::check(class_exists('SF_Crypto_Pay_Core_Application'), 'New Core application adapter not loaded');
        self::check(SF_Crypto_Pay_Core_Application::available(),'Vendored Core is unavailable');
        self::check(is_readable(SF_CRYPTO_PAY_DIR.'vendor/crypto-payment-core/autoload.php'), 'New Core autoload missing');
        self::check(is_readable(SF_CRYPTO_PAY_DIR.'BUILD-PROVENANCE.json'),'Reproducible build provenance missing');
        self::check(get_option('woocommerce_spatial_flow_crypto_settings')===$s['settings'],'Gateway settings modified by upgrade');
        self::check((int)get_option('sf_crypto_pay_page_id')===$s['page_id'],'Crypto page ID changed');
        self::check(get_post_status($s['page_id'])!==false, 'Crypto page disappeared');
        self::check(get_option(SF_CRYPTO_PAY_WORKSPACE_EPOCH_OPTION)===$s['epoch'],'Workspace epoch changed');
        self::check(self::count('sf_crypto_invoices')===$s['invoice_total'],'Historical invoice count changed');
        self::check(self::count('sf_crypto_transactions')===$s['transaction_total'],'Historical transaction count changed');
        self::check(self::count('sf_crypto_logs') >= $s['log_total'],'Historical logs were lost');
        foreach (['waiting','failed','paid'] as $key) {
            $v=$s[$key];
            self::check(wc_get_order($v['order_id']) instanceof WC_Order,'Historical Woo order missing: '.$key);
            self::check((string)self::invoice($v['invoice_id'],$v['order_id'])->invoice_id===$v['invoice_id'],
                'Historical invoice identity modified: '.$key);
        }
        self::check(self::invoice($s['failed']['invoice_id'],$s['failed']['order_id'])->status==='verification_failed',
            'Legacy failed invoice status changed');
        self::check(self::invoice($s['paid']['invoice_id'],$s['paid']['order_id'])->status==='paid_confirmed',
            'Legacy paid invoice status changed');
        self::check(self::transactionCount($s['paid_tx'])===1,'Historical ledger transaction missing');

        $waitingOrder=wc_get_order($s['waiting']['order_id']);
        $reused=SF_Crypto_Pay_Invoice_Service::create_or_reuse($waitingOrder);
        self::check(!is_wp_error($reused) && empty($reused['created']), 'Old waiting invoice was not reused');
        self::check($reused['invoice']->invoice_id===$s['waiting']['invoice_id'],'Waiting invoice ID changed');
        self::check(self::invoiceCount($waitingOrder->get_id())===1,'Old waiting invoice duplicated');

        self::$mode='success';
        $failedOrder=wc_get_order($s['failed']['order_id']);
        $failedInvoice=self::invoice($s['failed']['invoice_id'],$failedOrder->get_id());
        $calls=self::$httpCalls;
        self::check($failedOrder->get_meta('_sf_crypto_invoice_context_v1',true)==='', 'Legacy fixture unexpectedly has creation context');
        $retry=SF_Crypto_Pay_Payment_Service::verify_and_settle($failedOrder,$failedInvoice,str_repeat('c',64));
        self::check(!is_wp_error($retry) && empty($retry['ok']) && $retry['code']==='manual_review',
            'Legacy unpaid invoice without original context must require review: '.self::detail($retry));
        self::check(!wc_get_order($failedOrder->get_id())->is_paid(),'Historical unpaid order was silently settled');
        self::check(self::$httpCalls===$calls,'Missing legacy context unexpectedly queried provider');
        self::check(self::transactionCount(str_repeat('c',64))===0,'Missing legacy context claimed a transaction');
        self::check(wc_get_order($failedOrder->get_id())->get_meta('_sf_crypto_invoice_context_v1',true)==='',
            'Upgrade backfilled historical context from current mutable settings');
        self::check(self::invoiceCount($failedOrder->get_id())===1,'Historical failed invoice was replaced');
        $reviewed=self::invoice($failedInvoice->invoice_id,$failedOrder->get_id());
        self::check($reviewed->created_at===$failedInvoice->created_at,'Review changed historical creation time');
        self::check($reviewed->expires_at===$failedInvoice->expires_at,'Review renewed historical expiry');

        $paidOrder=wc_get_order($s['paid']['order_id']);
        $paidInvoice=self::invoice($s['paid']['invoice_id'],$paidOrder->get_id());
        $calls=self::$httpCalls;
        $again=SF_Crypto_Pay_Payment_Service::verify_and_settle($paidOrder,$paidInvoice,$s['paid_tx']);
        self::check(!is_wp_error($again) && !empty($again['ok']), 'Paid retry was not idempotent: '.self::detail($again));
        self::check(self::$httpCalls===$calls,'Paid replay unexpectedly queried provider');
        self::check(self::transactionCount($s['paid_tx'])===1,'Paid replay duplicated transaction claim');

        $new=self::createOldOrderInvoice();
        self::check($new['invoice']->status==='waiting_payment','Fresh post-upgrade Core invoice was not created');
        self::check(is_array($new['order']->get_meta('_sf_crypto_invoice_context_v1',true)),
            'Fresh post-upgrade invoice has no immutable creation context');
        $confirmed=SF_Crypto_Pay_Payment_Service::verify_and_settle($new['order'],$new['invoice'],str_repeat('d',64));
        self::check(!is_wp_error($confirmed) && !empty($confirmed['ok']), 'Fresh Core invoice did not confirm: '.self::detail($confirmed));
        self::check(wc_get_order($new['order']->get_id())->is_paid(),'Fresh post-upgrade order did not become paid');
        self::check(self::transactionCount(str_repeat('d',64))===1,'Fresh payment must have one transaction claim');
        return ['ok'=>true,'stage'=>'real-v030-after','preserved'=>true,'legacy_unpaid_requires_review'=>true,
            'new_invoice'=>true,'new_invoice_verified'=>true];
    }

    private static function createOldOrderInvoice(): array {
        $order=wc_create_order();
        self::check(!is_wp_error($order) && $order instanceof WC_Order,'Woo order creation failed');
        $order->set_payment_method('spatial_flow_crypto');
        $order->set_status('on-hold');
        $order->set_currency('USD');
        $order->set_billing_email('v030-upgrade@example.test');
        $order->set_total(12.50);
        $order->save();
        $result=SF_Crypto_Pay_Invoice_Service::create_or_reuse($order);
        self::check(!is_wp_error($result) && !empty($result['created']) && !empty($result['invoice']),
            'Invoice creation through active plugin failed: '.self::detail($result));
        return ['order'=>wc_get_order($order->get_id()),'invoice'=>$result['invoice']];
    }
    private static function snapshotOrder(array $v): array {
        return ['order_id'=>$v['order']->get_id(),'invoice_id'=>(string)$v['invoice']->invoice_id];
    }
    private static function invoice(string $id,int $orderId): object {
        $row=SF_Crypto_Pay_Invoice_Service::get_invoice($id,$orderId);
        self::check(is_object($row),'Invoice missing: '.$id);
        return $row;
    }
    private static function count(string $table): int {
        global $wpdb;
        return (int)$wpdb->get_var('SELECT COUNT(*) FROM '.$wpdb->prefix.$table);
    }
    private static function invoiceCount(int $id): int {
        global $wpdb;
        $table=$wpdb->prefix.'sf_crypto_invoices';
        return (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE order_id=%d",$id));
    }
    private static function transactionCount(string $hash): int {
        global $wpdb;
        $table=$wpdb->prefix.'sf_crypto_transactions';
        return (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE tx_hash=%s",$hash));
    }
    private static function detail($result): string {
        return is_wp_error($result) ? $result->get_error_code().':'.$result->get_error_message()
            : (is_array($result) ? wp_json_encode(array_intersect_key($result,array_flip(['ok','code','message']))) : gettype($result));
    }
    private static function httpResponse(array $body): array {
        return ['headers'=>['content-type'=>'application/json'],'body'=>wp_json_encode($body),
            'response'=>['code'=>200,'message'=>'OK'],'cookies'=>[],'filename'=>null];
    }
    private static function check(bool $ok,string $reason): void {
        if (!$ok) throw new RuntimeException($reason);
    }
}
CPC_V030_Upgrade_Acceptance::bootstrap();
