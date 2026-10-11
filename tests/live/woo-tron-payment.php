<?php
/**
 * TWO-PHASE live TRON -> real WooCommerce settlement acceptance.
 *
 * Usage on a dedicated staging WP database:
 *   CPC_WP_ROOT=/path/to/wp CPC_TRON_RECEIVER=TPUBLIC... \
 *     CPC_TRON_AMOUNT_USDT=1.00 php tests/live/woo-tron-payment.php prepare
 *   CPC_WP_ROOT=/path/to/wp CPC_TRON_TX_HASH=<confirmed-tx> \
 *     php tests/live/woo-tron-payment.php settle
 *
 * Staging only; never run this test on a production shop. The test does not
 * send any money, hold private keys or construct wallet signatures. It creates
 * a REAL invoice before funds are sent and remembers its server timestamp.
 */
declare(strict_types=1);

$wpRoot = trim((string)(getenv('CPC_WP_ROOT') ?: ''));
if ($wpRoot === '' || !is_readable($wpRoot . '/wp-load.php')) {
    fwrite(STDERR, "CPC_WP_ROOT must point to a dedicated staging WordPress directory.\n");
    exit(2);
}
require_once $wpRoot . '/wp-load.php';

function cpcLiveWooCheck(bool $ok, string $reason): void {
    if (!$ok) throw new RuntimeException($reason);
}
function cpcLiveWooPrint(array $data): void {
    echo 'CPC_WOO_TRON_LIVE=' . wp_json_encode($data) . PHP_EOL;
}
function cpcLiveWooAmount(string $text): array {
    // Accept USD cents as a deliberately exact small USDT test fixture.
    // WooCommerce still controls how the checkout's USD total is represented.
    cpcLiveWooCheck(preg_match('/^(0|[1-5])(?:\.([0-9]{1,2}))?$/D', $text) === 1,
        'Staging test amount must be 0.01 through 5.00 USDT, with <=2 decimals.');
    $p=explode('.', $text, 2);
    $cents=((int)$p[0])*100+(int)str_pad($p[1]??'',2,'0',STR_PAD_RIGHT);
    cpcLiveWooCheck($cents>=1 && $cents<=500,'Small transfer must be between 0.01 and 5.00 USDT.');
    return [number_format($cents/100,2,'.',''),(string)($cents*10000)];
}
function cpcLiveWooCountLedger(string $hash): int {
    global $wpdb;
    return (int)$wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}sf_crypto_transactions WHERE chain_code=%s AND tx_hash=%s",
        'TRON',strtolower($hash)
    ));
}
function cpcLiveWooOrder(): WC_Order {
    $order=wc_create_order();
    cpcLiveWooCheck($order instanceof WC_Order,'Failed to create an actual Woo test order.');
    $order->set_currency('USD');
    $order->set_payment_method('spatial_flow_crypto');
    $order->set_status('on-hold');
    $order->set_billing_email('crypto-live-test@example.test');
    return $order;
}
function cpcLiveWooResult($value): array {
    if (is_wp_error($value)) return ['ok'=>false,'code'=>$value->get_error_code()];
    if (!is_array($value)) return ['ok'=>false,'code'=>'invalid_result'];
    return ['ok'=>!empty($value['ok']),'code'=>(string)($value['code']??'unknown')];
}

try {
    // Strong staging safety gate; never silently create test orders in production.
    cpcLiveWooCheck(function_exists('wp_get_environment_type') &&
        in_array(wp_get_environment_type(),['local','development','staging'],true),
        'Refusing live-payment acceptance on a WordPress production environment.');
    cpcLiveWooCheck(getenv('CPC_LIVE_TEST_ACK')==='ISOLATED_STAGING_ONLY',
        'Set CPC_LIVE_TEST_ACK=ISOLATED_STAGING_ONLY to opt in to editing the staging store.');
    cpcLiveWooCheck(class_exists('WooCommerce') && class_exists('SF_Crypto_Pay_Invoice_Service') &&
        class_exists('SF_Crypto_Pay_Payment_Service') &&
        class_exists('SF_Crypto_Pay_Core_Application') &&
        SF_Crypto_Pay_Core_Application::available(),
        'The current Core-backed WooCommerce crypto plugin must be enabled.');

    $action=$argv[1]??'';
    $snapshotKey='cpc_live_tron_acceptance_v1';

    if ($action==='prepare') {
        cpcLiveWooCheck(!get_option($snapshotKey,false),
            'This dedicated staging database already has an acceptance record. Resolve it before another test.');
        $receiver=trim((string)(getenv('CPC_TRON_RECEIVER')?:''));
        $normal=\CryptoPaymentCore\Tron\AddressCodec::normalizeToHex($receiver);
        cpcLiveWooCheck($normal!=='','CPC_TRON_RECEIVER must be a valid public mainnet TRON address.');
        [$decimal,$raw]=cpcLiveWooAmount(trim((string)(getenv('CPC_TRON_AMOUNT_USDT')?:'')));

        sf_crypto_pay_activate();
        $old=get_option('woocommerce_spatial_flow_crypto_settings',[]);
        cpcLiveWooCheck(is_array($old),'Gateway settings are invalid.');
        update_option('woocommerce_spatial_flow_crypto_settings',array_merge($old,[
            'enabled'=>'yes','tron_network_mode'=>'mainnet',
            'receiver_address'=>$receiver,'trongrid_api_base'=>'https://api.trongrid.io',
            'expiry_minutes'=>'60','project2_workspace_enabled'=>'yes',
            'sandbox_mode'=>'no',
        ]));
        $order=cpcLiveWooOrder();
        $order->set_total($decimal);
        $order->save();
        $result=SF_Crypto_Pay_Invoice_Service::create_or_reuse($order);
        cpcLiveWooCheck(!is_wp_error($result) && is_array($result) &&
            !empty($result['created']) && isset($result['invoice']),
            'Core-backed Woo test invoice creation failed.');
        $invoice=$result['invoice'];
        cpcLiveWooCheck((string)$invoice->status==='waiting_payment',
            'New staging invoice must be awaiting a real payment.');
        cpcLiveWooCheck((string)$invoice->expected_amount_raw===$raw,
            'Created invoice raw amount does not equal chosen test amount.');
        cpcLiveWooCheck(\CryptoPaymentCore\Tron\AddressCodec::normalizeToHex((string)$invoice->receiver_address)===$normal,
            'Created invoice receiver changed.');
        $createdAt=(string)$invoice->created_at;
        $created=strtotime($createdAt.' UTC');
        cpcLiveWooCheck($created!==false && abs(time()-$created)<180,
            'Invoice does not have a real current UTC creation timestamp.');
        $record=[
            'order_id'=>$order->get_id(),
            'invoice_id'=>(string)$invoice->invoice_id,
            'receiver_hex'=>$normal,
            'expected_amount_raw'=>$raw,
            'created_at_utc'=>$createdAt,
            'expires_at_utc'=>(string)$invoice->expires_at,
            'stage'=>'awaiting_real_transfer',
        ];
        cpcLiveWooCheck(add_option($snapshotKey,$record,'',false),
            'Could not atomically persist staging acceptance record.');
        cpcLiveWooPrint([
            'ok'=>true,'stage'=>'prepared_real_invoice_before_transfer',
            'order_id'=>$order->get_id(),'invoice_id'=>$record['invoice_id'],
            'receiver'=>$receiver,'amount_usdt'=>$decimal,'amount_raw'=>$raw,
            'created_at_utc'=>$createdAt,'expires_at_utc'=>$record['expires_at_utc'],
            'next'=>'Send exactly this amount (or slightly more) of genuine TRON mainnet USDT to the printed public receiver from your own wallet. Then provide only the transaction hash to settle. Never enter seed/private keys.',
            'funds_sent_by_script'=>false,
        ]);
    } elseif ($action==='preflight') {
        // Read-only last check immediately BEFORE any merchant-controlled transfer.
        // This action never sends, signs, verifies or claims a transaction.
        $record=get_option($snapshotKey,false);
        cpcLiveWooCheck(is_array($record) && ($record['stage']??'')==='awaiting_real_transfer',
            'No unpaid, previously prepared staging acceptance invoice exists.');
        $orderId=(int)($record['order_id']??0);
        $invoiceId=(string)($record['invoice_id']??'');
        cpcLiveWooCheck($orderId>0 && $invoiceId!=='',
            'Stored acceptance identity is missing.');
        $order=wc_get_order($orderId);
        cpcLiveWooCheck($order instanceof WC_Order && !$order->is_paid()
            && $order->has_status('on-hold'),
            'Staging order is missing, paid or no longer on hold.');
        cpcLiveWooCheck($order->get_currency()==='USD' &&
            $order->get_payment_method()==='spatial_flow_crypto',
            'Order currency or gateway differs from the acceptance invoice.');
        $invoice=SF_Crypto_Pay_Invoice_Service::get_invoice($invoiceId,$orderId);
        cpcLiveWooCheck(is_object($invoice) && (string)$invoice->status==='waiting_payment'
            && (string)$invoice->tx_hash==='',
            'Original invoice is missing, no longer waiting or already has a transaction.');
        cpcLiveWooCheck((string)$invoice->chain_code==='TRON'
            && (string)$invoice->token_code==='USDT',
            'Original invoice is not TRON mainnet USDT.');
        cpcLiveWooCheck((string)$invoice->invoice_id===$invoiceId
            && (int)$invoice->order_id===$orderId,
            'Stored acceptance invoice/order binding changed.');
        cpcLiveWooCheck((string)$invoice->created_at===(string)($record['created_at_utc']??'')
            && (string)$invoice->expires_at===(string)($record['expires_at_utc']??'')
            && (string)$invoice->expected_amount_raw===(string)($record['expected_amount_raw']??''),
            'Immutable invoice timestamps or expected amount changed.');
        $receiverHex=\CryptoPaymentCore\Tron\AddressCodec::normalizeToHex(
            (string)$invoice->receiver_address);
        cpcLiveWooCheck($receiverHex!=='' && $receiverHex===(string)($record['receiver_hex']??''),
            'Original receiving address changed or is invalid.');
        [$orderTotal,$orderRaw]=cpcLiveWooAmount((string)$order->get_total());
        cpcLiveWooCheck($orderRaw===(string)$record['expected_amount_raw'],
            'Woo order total no longer agrees with the original payment amount.');
        $settings=get_option('woocommerce_spatial_flow_crypto_settings',[]);
        cpcLiveWooCheck(is_array($settings)
            && ($settings['tron_network_mode']??'')==='mainnet'
            && ($settings['sandbox_mode']??'')==='no'
            && ($settings['enabled']??'')==='yes'
            && ($settings['trongrid_api_base']??'')==='https://api.trongrid.io'
            && \CryptoPaymentCore\Tron\AddressCodec::normalizeToHex(
                (string)($settings['receiver_address']??''))===$receiverHex,
            'Current gateway configuration is not the original mainnet receiver.');
        $created=strtotime((string)$record['created_at_utc'].' UTC');
        $expires=strtotime((string)$record['expires_at_utc'].' UTC');
        cpcLiveWooCheck($created!==false && $expires!==false && $expires>$created,
            'Invoice timestamps cannot be validated.');
        $now=time();
        cpcLiveWooCheck($created<=$now && $expires-$now>=900,
            'Invoice has less than 15 minutes remaining or its time is invalid; DO NOT SEND.');
        global $wpdb;
        $claims=(int)$wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}sf_crypto_transactions WHERE invoice_id=%s AND order_id=%d",
            $invoiceId,$orderId
        ));
        cpcLiveWooCheck($claims===0,
            'This invoice already has a transaction ledger claim; DO NOT SEND.');
        cpcLiveWooPrint([
            'ok'=>true,'stage'=>'pre_send_gate_pass','order_id'=>$orderId,
            'invoice_id'=>$invoiceId,'receiver'=>\CryptoPaymentCore\Tron\AddressCodec::hexToBase58Check($receiverHex),
            'amount_usdt'=>$orderTotal,'amount_raw'=>$orderRaw,
            'created_at_utc'=>$record['created_at_utc'],
            'expires_at_utc'=>$record['expires_at_utc'],
            'seconds_remaining'=>$expires-$now,
            'order_unpaid'=>true,'invoice_waiting'=>true,
            'ledger_claims'=>0,'mainnet'=>true,
            'wallet_ownership_verified_by_script'=>false,
            'funds_sent_by_script'=>false,
            'next'=>'Manually confirm you control the displayed receiving address and recheck network/amount in your wallet. Only the wallet owner may authorize the transfer.',
        ]);
    } elseif ($action==='settle') {
        $record=get_option($snapshotKey,false);
        cpcLiveWooCheck(is_array($record) &&
            in_array($record['stage']??'', ['awaiting_real_transfer','settled'],true),
            'No actual previously prepared Woo acceptance invoice exists.');
        $tx=strtolower(trim((string)(getenv('CPC_TRON_TX_HASH')?:'')));
        cpcLiveWooCheck(preg_match('/^[a-f0-9]{64}$/D',$tx)===1,'Confirmed 64-hex TRON tx hash required.');
        cpcLiveWooCheck(time() >= strtotime($record['created_at_utc'].' UTC'),
            'This invoice has an invalid future creation time.');
        $order=wc_get_order((int)$record['order_id']);
        cpcLiveWooCheck($order instanceof WC_Order,'Original Woo order disappeared.');
        $invoice=SF_Crypto_Pay_Invoice_Service::get_invoice($record['invoice_id'],(int)$record['order_id']);
        cpcLiveWooCheck(is_object($invoice),'Original invoice disappeared.');
        cpcLiveWooCheck((string)$invoice->created_at===$record['created_at_utc'],
            'Authoritative invoice creation time changed between preparation and settlement.');
        cpcLiveWooCheck((string)$invoice->expected_amount_raw===$record['expected_amount_raw'],
            'Invoice expected amount changed between preparation and settlement.');
        cpcLiveWooCheck((string)$invoice->expires_at===$record['expires_at_utc'],
            'Invoice expiration changed between preparation and settlement.');
        cpcLiveWooCheck(\CryptoPaymentCore\Tron\AddressCodec::normalizeToHex((string)$invoice->receiver_address)===$record['receiver_hex'],
            'Invoice receiving address changed between preparation and settlement.');
        $settings=get_option('woocommerce_spatial_flow_crypto_settings',[]);
        cpcLiveWooCheck(($settings['tron_network_mode']??'')==='mainnet',
            'Gateway is not configured for real TRON mainnet.');

        // Read-only provider preflight MUST run before a Core/Woo write.
        // The normal verifier retains a 5-minute legacy compatibility grace
        // window; a merchant-funded fresh-invoice acceptance must not.
        $verifier=SF_Crypto_Pay_Core_Bridge::create_chain_verifier(
            (string)$invoice->chain_code,(string)$invoice->token_code
        );
        cpcLiveWooCheck($verifier instanceof \CryptoPaymentCore\Chain\ChainVerifier,
            'Production Core TRON verifier is unavailable for live preflight.');
        $preflight=$verifier->verify(new \CryptoPaymentCore\Chain\VerificationRequest(
            $tx,(string)$invoice->receiver_address,(string)$invoice->expected_amount_raw,
            $record['created_at_utc']
        ));
        cpcLiveWooCheck($preflight->isOk(),
            'Read-only live TRON preflight did not match original invoice: '
            .($preflight->code()??'unknown'));
        $proof=$preflight->toArray();
        $proofTime=strtotime((string)($proof['block_timestamp']??'').' UTC');
        $invoiceTime=strtotime($record['created_at_utc'].' UTC');
        cpcLiveWooCheck($proofTime!==false && $invoiceTime!==false && $proofTime >= $invoiceTime,
            'The on-chain transfer must be at or after the stored invoice creation time; no Woo state has been changed.');
        $expiresTime=strtotime($record['expires_at_utc'].' UTC');
        cpcLiveWooCheck($expiresTime!==false && $proofTime <= $expiresTime,
            'The on-chain transfer occurred after this invoice expired; no Woo state has been changed.');
        // The production service re-verifies the provider response and
        // atomically claims the transaction; this preflight does not settle.
        $first=SF_Crypto_Pay_Payment_Service::verify_and_settle($order,$invoice,$tx);
        $result=cpcLiveWooResult($first);
        if (!$result['ok']) {
            cpcLiveWooPrint(['ok'=>false,'stage'=>'real_provider_submission_rejected',
                'code'=>$result['code'],'order_id'=>$order->get_id(),
                'explanation'=>'No successful settlement was claimed; inspect the authoritative Woo/Core status before retrying.']);
            exit(1);
        }
        cpcLiveWooCheck(wc_get_order($order->get_id())->is_paid(),'Core verified tx but Woo order is not paid.');
        cpcLiveWooCheck(cpcLiveWooCountLedger($tx)===1,'Real mainnet tx claim was not unique.');

        // The Core verifier maintains a five-minute legacy invoice-time
        // tolerance. This stricter merchant-funded acceptance must prove that
        // the on-chain transfer was actually included AFTER our real invoice
        // was created, not merely inside that legacy tolerance window.
        global $wpdb;
        $ledgerTable=$wpdb->prefix.'sf_crypto_transactions';
        $ledger=$wpdb->get_row($wpdb->prepare(
            "SELECT invoice_id,order_id,block_timestamp,amount_raw FROM {$ledgerTable} WHERE chain_code=%s AND tx_hash=%s",
            'TRON',$tx
        ),ARRAY_A);
        cpcLiveWooCheck(is_array($ledger) &&
            (string)$ledger['invoice_id']===$record['invoice_id'] &&
            (int)$ledger['order_id']===(int)$record['order_id'],
            'Real transaction claim does not belong to the prepared invoice.');
        $chainTime=strtotime((string)($ledger['block_timestamp']??'').' UTC');
        $invoiceTime=strtotime($record['created_at_utc'].' UTC');
        cpcLiveWooCheck($chainTime!==false && $invoiceTime!==false && $chainTime >= $invoiceTime,
            'Merchant-funded acceptance requires an actual transfer on or AFTER invoice creation; old transfers are not valid evidence.');

        $freshInvoice=SF_Crypto_Pay_Invoice_Service::get_invoice($record['invoice_id'],(int)$record['order_id']);
        cpcLiveWooCheck($freshInvoice->status==='paid_confirmed','Actual Woo invoice was not marked confirmed.');

        $again=SF_Crypto_Pay_Payment_Service::verify_and_settle(
            wc_get_order($order->get_id()),$freshInvoice,$tx);
        cpcLiveWooCheck(cpcLiveWooResult($again)['ok'],
            'Replaying the identical real tx did not return safe idempotent success.');
        cpcLiveWooCheck(cpcLiveWooCountLedger($tx)===1,'Replay duplicated the ledger.');

        $record['stage']='settled';
        $record['transaction_hash']=$tx;
        update_option($snapshotKey,$record,false);
        cpcLiveWooPrint(['ok'=>true,'stage'=>'real_transfer_settled_in_actual_woo_order',
            'order_id'=>$order->get_id(),'invoice_id'=>$record['invoice_id'],
            'tx_hash'=>$tx,'invoice_status'=>$freshInvoice->status,
            'woo_paid'=>true,'tx_claims'=>1,'exact_replay_idempotent'=>true,
            'funds_sent_by_script'=>false]);
    } else {
        throw new RuntimeException('Usage: php tests/live/woo-tron-payment.php prepare|settle');
    }
} catch (Throwable $e) {
    fwrite(STDERR,'CPC_WOO_TRON_LIVE_ERROR='.$e->getMessage().PHP_EOL);
    exit(1);
}
