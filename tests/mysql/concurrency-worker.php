<?php
/**
 * True multi-process WooCommerce/MySQL order-lock and payment-race worker.
 *
 * Invocation: CPC_WP_ROOT=/path/to/wp php worker.php <action> [arguments...]
 * This file runs in an isolated CI WordPress installation only.
 */
declare(strict_types=1);

$root = getenv('CPC_WP_ROOT');
if (!is_string($root) || '' === $root || !is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "CPC_WP_ROOT is not a configured WordPress installation\n");
    exit(2);
}
require_once $root . '/wp-load.php';

function cpcAssert(bool $value, string $message): void {
    if (!$value) {
        throw new RuntimeException($message);
    }
}
function cpcResult(array $value): void {
    echo 'CPC_MYSQL_RESULT=' . wp_json_encode($value) . "\n";
}
function cpcOrder(int $id): WC_Order {
    $order = wc_get_order($id);
    cpcAssert($order instanceof WC_Order, 'Woo order missing: ' . $id);
    return $order;
}
function cpcInvoice(int $orderId): object {
    $invoice = SF_Crypto_Pay_Invoice_Service::get_current_invoice($orderId);
    cpcAssert(is_object($invoice), 'No invoice for Woo order ' . $orderId);
    return $invoice;
}
function cpcCountInvoices(int $orderId): int {
    global $wpdb;
    $table = $wpdb->prefix . 'sf_crypto_invoices';
    return (int)$wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$table} WHERE order_id = %d", $orderId
    ));
}
function cpcTxCount(string $hash): int {
    global $wpdb;
    $table = $wpdb->prefix . 'sf_crypto_transactions';
    return (int)$wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$table} WHERE chain_code = %s AND tx_hash = %s",
        'TRON', strtolower($hash)
    ));
}
function cpcGate(): void {
    $ready = getenv('CPC_READY_FILE');
    $gate = getenv('CPC_START_GATE');
    if (!$ready || !$gate) return;
    file_put_contents($ready, (string)getmypid());
    $deadline = microtime(true) + 25;
    while (!file_exists($gate)) {
        cpcAssert(microtime(true) < $deadline, 'Coordinator did not open the concurrency start gate');
        usleep(10000);
    }
}
function cpcHttpFixture($preempt, $args, $url) {
    if (strpos((string)$url, 'trongrid') === false) return $preempt;
    $response = null;
    if (strpos((string)$url, '/v1/transactions/') !== false && strpos((string)$url, '/events') !== false) {
        $response = ['data' => [[
            'event_name' => 'Transfer',
            'contract_address' => '41a614f803b6fd780986a42c78ec9c7f77e6ded13c',
            'result' => [
                'from' => '411111111111111111111111111111111111111111',
                'to' => '412222222222222222222222222222222222222222',
                'value' => '12500000',
            ],
            'block_number' => 76543210,
            'block_timestamp' => time() * 1000,
        ]]];
    } elseif (strpos((string)$url, '/wallet/gettransactioninfobyid') !== false) {
        $response = [];
    } else {
        throw new RuntimeException('Unexpected TronGrid fixture URL: ' . $url);
    }
    return ['headers' => ['content-type' => 'application/json'],
        'body' => wp_json_encode($response),
        'response' => ['code' => 200, 'message' => 'OK'],
        'cookies' => [], 'filename' => null];
}

try {
    global $wpdb;
    cpcAssert(class_exists('WooCommerce'), 'WooCommerce not active');
    cpcAssert(class_exists('SF_Crypto_Pay_Order_Lock'), 'Real Woo lock class not active');
    cpcAssert($wpdb->dbh instanceof mysqli, 'Real MySQL/MariaDB mysqli connection required');
    $dbVersion = (string)$wpdb->get_var('SELECT VERSION()');
    cpcAssert($dbVersion !== '', 'Database server is unavailable');

    $action = $argv[1] ?? '';
    $orderId = (int)($argv[2] ?? 0);

    if ($action === 'init') {
        sf_crypto_pay_activate();
        update_option('woocommerce_spatial_flow_crypto_settings', [
            'enabled' => 'yes', 'tron_network_mode' => 'mainnet',
            'receiver_address' => '412222222222222222222222222222222222222222',
            'trongrid_api_base' => 'https://api.trongrid.io',
            'trongrid_api_key' => '', 'expiry_minutes' => '45',
            'project2_workspace_enabled' => 'yes',
        ]);
        $ids = [];
        for ($i=0; $i<4; ++$i) {
            $order=wc_create_order();
            cpcAssert($order instanceof WC_Order, 'Failed to create Woo order');
            $order->set_payment_method('spatial_flow_crypto');
            $order->set_status('on-hold');
            $order->set_currency('USD');
            $order->set_billing_email('mysql-concurrency@example.test');
            $order->set_total(12.50);
            $order->save();
            $ids[] = $order->get_id();
        }
        update_option('cpc_mysql_concurrency_orders', $ids);
        cpcResult(['ok'=>true,'stage'=>'init','orders'=>$ids,'db'=>$dbVersion,
            'core'=>class_exists('SF_Crypto_Pay_Core_Application')]);
    } elseif ($action === 'hold') {
        cpcAssert($orderId>0, 'Order required');
        $acquired=SF_Crypto_Pay_Order_Lock::acquire($orderId, 0);
        cpcAssert($acquired===true, 'Could not acquire real MySQL named lock');
        $key=SF_Crypto_Pay_Order_Lock::key($orderId);
        $held=(string)$wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)', $key));
        $conn=(string)$wpdb->get_var('SELECT CONNECTION_ID()');
        cpcAssert($held!=='' && $held===$conn, 'The named lock was NOT held by the actual MySQL connection');
        $ready=getenv('CPC_READY_FILE');
        cpcAssert(is_string($ready) && $ready!=='', 'CPC_READY_FILE required for lock holder');
        file_put_contents($ready, (string)getmypid());
        $release=getenv('CPC_RELEASE_FILE');
        cpcAssert(is_string($release) && $release!=='', 'CPC_RELEASE_FILE required');
        $deadline=microtime(true)+25;
        while(!file_exists($release)) {
            cpcAssert(microtime(true)<$deadline,'Coordinator never released holder');
            usleep(10000);
        }
        SF_Crypto_Pay_Order_Lock::release($orderId);
        $free=$wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)', $key));
        cpcAssert($free===null, 'RELEASE_LOCK did not free MySQL named lock');
        cpcResult(['ok'=>true,'held_by'=>$conn,'released'=>true]);
    } elseif ($action === 'contend') {
        $timeout=(int)($argv[3]??0);
        $before=microtime(true);
        $called=false;
        $r=SF_Crypto_Pay_Order_Lock::with_lock($orderId,
            static function() use (&$called) { $called=true; return 'incorrect'; },$timeout);
        $elapsed=microtime(true)-$before;
        cpcAssert(is_wp_error($r) && $r->get_error_code()==='sf_crypto_lock_busy',
            'Same-order competing MySQL lock must fail closed as busy');
        cpcAssert(!$called,'Callback ran despite contested named lock');
        if ($timeout>0) cpcAssert($elapsed>=0.7,'GET_LOCK did not honor timeout');
        cpcResult(['ok'=>true,'busy'=>true,'timeout'=>$timeout,'elapsed_seconds'=>$elapsed]);
    } elseif ($action === 'different') {
        $r=SF_Crypto_Pay_Order_Lock::with_lock($orderId, static function(){ return 'different-ok'; },0);
        cpcAssert($r==='different-ok','Different order should proceed while first order is held');
        cpcResult(['ok'=>true,'independent_scope'=>true]);
    } elseif ($action === 'reentrant') {
        $key=SF_Crypto_Pay_Order_Lock::key($orderId);
        $r=SF_Crypto_Pay_Order_Lock::with_lock($orderId,static function()use($orderId,$wpdb,$key){
            $once=(string)$wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)',$key));
            $twice=SF_Crypto_Pay_Order_Lock::with_lock($orderId,static function() {return 'nested';},0);
            cpcAssert($twice==='nested','Reentrant nested lock failed');
            $still=(string)$wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)',$key));
            cpcAssert($once!=='' && $once===$still,'Nested release unlocked outer scope');
            return 'reentrant-ok';
        },0);
        cpcAssert($r==='reentrant-ok','Reentrant outer lock failed');
        cpcAssert($wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)',$key))===null,
            'Outer release did not free named lock');
        try {
            SF_Crypto_Pay_Order_Lock::with_lock($orderId,static function(){
                throw new RuntimeException('expected-sentinel');
            },0);
            throw new RuntimeException('Callback exception was swallowed');
        } catch (RuntimeException $e) {
            cpcAssert($e->getMessage()==='expected-sentinel','Wrong callback exception propagated');
        }
        cpcAssert($wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)',$key))===null,
            'Callback exception leaked named lock');
        cpcResult(['ok'=>true,'reentrant'=>true,'exception_release'=>true]);
    } elseif ($action === 'acquire-after') {
        $r=SF_Crypto_Pay_Order_Lock::with_lock($orderId,static function(){return 'acquired';},0);
        cpcAssert($r==='acquired', 'Lock not available after holder release/crash');
        cpcResult(['ok'=>true,'acquired_after'=>true]);
    } elseif ($action === 'invoice') {
        cpcGate();
        $result=SF_Crypto_Pay_Invoice_Service::create_or_reuse(cpcOrder($orderId));
        cpcAssert(!is_wp_error($result),
            'Concurrent invoice create failed: '.(is_wp_error($result)?$result->get_error_code():gettype($result)));
        cpcAssert(is_array($result)&&is_object($result['invoice']), 'Invoice response malformed');
        cpcResult(['ok'=>true,'invoice_id'=>$result['invoice']->invoice_id,
            'created'=>(bool)$result['created']]);
    } elseif ($action === 'seed') {
        cpcAssert(class_exists('SF_Crypto_Pay_Core_Application'), 'Core required to seed settlement race');
        $ids=get_option('cpc_mysql_concurrency_orders',[]);
        cpcAssert(is_array($ids)&&count($ids)===4,'Test orders missing');
        $prepared=[];
        foreach ([$ids[1],$ids[2]] as $id) {
            $result=SF_Crypto_Pay_Invoice_Service::create_or_reuse(cpcOrder((int)$id));
            cpcAssert(!is_wp_error($result)&&is_object($result['invoice']),
                'Cannot seed independent payment invoices');
            $prepared[]=$result['invoice']->invoice_id;
        }
        cpcResult(['ok'=>true,'invoice_ids'=>$prepared]);
    } elseif ($action === 'settle') {
        cpcAssert(class_exists('SF_Crypto_Pay_Core_Application'), 'Core required for settlement');
        add_filter('pre_http_request','cpcHttpFixture',10,3);
        cpcGate();
        $hash=str_repeat('d',64);
        $order=cpcOrder($orderId);
        $result=SF_Crypto_Pay_Payment_Service::verify_and_settle($order,cpcInvoice($orderId),$hash);
        $ok=!is_wp_error($result) && !empty($result['ok']);
        $code=is_wp_error($result)?$result->get_error_code():(string)($result['code']??'unknown');
        cpcResult(['ok'=>true,'settled'=>$ok,'code'=>$code,
            'paid'=>wc_get_order($orderId)->is_paid()]);
    } elseif ($action === 'assert-state') {
        $ids=get_option('cpc_mysql_concurrency_orders',[]);
        cpcAssert(is_array($ids)&&count($ids)===4,'Test orders missing');
        cpcAssert(cpcCountInvoices((int)$ids[0])===1,'Concurrent invoice creation persisted duplicate invoices');
        foreach ([$ids[1],$ids[2]] as $id) {
            cpcAssert(cpcCountInvoices((int)$id)===1,'Competing payment has invalid invoice count');
        }
        $txCount=cpcTxCount(str_repeat('d',64));
        cpcAssert($txCount===1,'Same transaction hash claimed '.$txCount.' times');
        $paid=[];
        foreach ([$ids[1],$ids[2]] as $id) $paid[]=cpcOrder((int)$id)->is_paid();
        cpcAssert(count(array_filter($paid))===1,
            'Duplicate tx race must settle exactly ONE of two independent Woo orders');
        $row=$wpdb->get_row($wpdb->prepare(
            "SELECT order_id,invoice_id FROM {$wpdb->prefix}sf_crypto_transactions WHERE chain_code=%s AND tx_hash=%s",
            'TRON',str_repeat('d',64)),ARRAY_A);
        cpcAssert(in_array((int)$row['order_id'],[(int)$ids[1],(int)$ids[2]],true),
            'Ledger claim owner is not one of the competing orders');
        $index=$wpdb->get_results('SHOW INDEX FROM '.$wpdb->prefix.'sf_crypto_transactions',ARRAY_A);
        $unique=false;
        foreach($index as $entry) {
            if (($entry['Key_name']??'')==='unique_chain_tx' && (int)($entry['Non_unique']??1)===0) {
                $unique=true;break;
            }
        }
        cpcAssert($unique,'MySQL transaction uniqueness index absent');
        cpcResult(['ok'=>true,'single_invoice'=>true,'one_ledger_claim'=>$txCount,
            'one_woo_order_paid'=>true,'db_unique_index'=>true]);
    } else {
        throw new RuntimeException('Unknown CI worker action: '.$action);
    }
} catch (Throwable $e) {
    cpcResult(['ok'=>false,'error'=>$e->getMessage(),'action'=>$argv[1]??'']);
    exit(1);
}
