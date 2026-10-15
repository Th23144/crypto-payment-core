<?php
/**
 * Real Nile/Shasta TEST TOKEN -> WooCommerce settlement. Never mainnet.
 * The wallet owner performs every transfer. No simulation proves settlement.
 * Run only through tools/tron-testnet.sh in a dedicated testnet Compose stack.
 */
declare(strict_types=1);

$wpRoot=trim((string)(getenv('CPC_WP_ROOT')?:''));
if($wpRoot===''||!is_readable($wpRoot.'/wp-load.php')){
    fwrite(STDERR,"Dedicated staging WordPress required.\n"); exit(2);
}
require_once $wpRoot.'/wp-load.php';

function tnCheck(bool $condition,string $message): void {
    if(!$condition) throw new RuntimeException($message);
}
function tnEmit(array $data): void {
    echo 'CPC_WOO_TRON_TESTNET='.wp_json_encode($data).PHP_EOL;
}
function tnRawAmount(string $input): array {
    tnCheck(preg_match('/^(0|[1-5])(?:\.([0-9]{1,2}))?$/D',$input)===1,
        'Test amount must be 0.01–5.00 with at most two decimal places.');
    $parts=explode('.',$input,2);
    $cents=((int)$parts[0])*100+(int)str_pad($parts[1]??'',2,'0',STR_PAD_RIGHT);
    tnCheck($cents>=1&&$cents<=500,'Amount outside 0.01–5.00 range.');
    return [number_format($cents/100,2,'.',''),(string)($cents*10000)];
}
function tnResult($result): array {
    if(is_wp_error($result)) return ['ok'=>false,'code'=>$result->get_error_code()];
    return is_array($result)?['ok'=>!empty($result['ok']),'code'=>(string)($result['code']??'unknown')]:['ok'=>false,'code'=>'invalid_result'];
}
function tnTokenCall(string $apiBase,string $contract,string $receiver,string $method): string {
    $response=wp_remote_post($apiBase.'/wallet/triggerconstantcontract',[
        'timeout'=>20,'redirection'=>0,
        'headers'=>['Accept'=>'application/json','Content-Type'=>'application/json'],
        'body'=>wp_json_encode([
            'owner_address'=>$receiver,'contract_address'=>$contract,
            'function_selector'=>$method,'visible'=>true,
        ]),
    ]);
    tnCheck(!is_wp_error($response),'Testnet contract read-only RPC unavailable; DO NOT SEND.');
    tnCheck(wp_remote_retrieve_response_code($response)===200,
        'Testnet contract RPC returned HTTP error; DO NOT SEND.');
    $data=json_decode((string)wp_remote_retrieve_body($response),true);
    tnCheck(is_array($data)&&($data['result']['result']??false)===true
        &&isset($data['constant_result'][0])&&is_string($data['constant_result'][0])
        &&preg_match('/^[a-f0-9]+$/iD',$data['constant_result'][0])===1,
        'Testnet token contract returned no valid constant_result; DO NOT SEND.');
    return strtolower($data['constant_result'][0]);
}
function tnTokenProof(string $base,string $contract,string $receiver): void {
    $decimals=tnTokenCall($base,$contract,$receiver,'decimals()');
    tnCheck(strlen($decimals)===64
        &&substr($decimals,0,62)===str_repeat('0',62)
        &&substr($decimals,-2)==='06',
        'Selected testnet token must have exactly 6 decimals; DO NOT SEND.');
    $encoded=tnTokenCall($base,$contract,$receiver,'symbol()');
    tnCheck(strlen($encoded)>=64&&strlen($encoded)%64===0,
        'Invalid testnet token symbol encoding.');
    $bytes=hex2bin($encoded);
    tnCheck($bytes!==false,'Invalid token symbol encoding.');
    if(strlen($bytes)>=96&&substr($bytes,0,31)===str_repeat("\0",31)
        &&ord($bytes[31])===32){
        $len=ord($bytes[63]);
        tnCheck(substr($bytes,32,31)===str_repeat("\0",31)
            &&$len>0&&$len<=32,'Invalid dynamic USDT symbol length.');
        $symbol=substr($bytes,64,$len);
    } else {
        $symbol=rtrim(substr($bytes,0,32),"\0");
    }
    tnCheck($symbol==='USDT','Token symbol is not USDT; DO NOT SEND.');
}
function tnGateway(string $mode,string $api,string $contractHex,string $receiverHex): void {
    $settings=get_option('woocommerce_spatial_flow_crypto_settings',[]);
    tnCheck(is_array($settings)
        &&($settings['enabled']??'')==='yes'
        &&($settings['sandbox_mode']??'')==='no'
        &&($settings['tron_network_mode']??'')===$mode
        &&($settings['trongrid_api_base']??'')===$api
        &&function_exists('sf_crypto_pay_get_tron_api_base')
        &&sf_crypto_pay_get_tron_api_base($settings,$mode)===$api
        &&function_exists('sf_crypto_pay_get_usdt_contract_hex')
        &&sf_crypto_pay_get_usdt_contract_hex($settings,$mode)===$contractHex
        &&\CryptoPaymentCore\Tron\AddressCodec::normalizeToHex(
            (string)($settings['receiver_address']??''))===$receiverHex,
        'Network/provider/contract/receiver/sandbox drift; DO NOT SEND.');
}
function tnLedger(string $chain,string $tx): int {
    global $wpdb;
    return (int)$wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}sf_crypto_transactions WHERE chain_code=%s AND tx_hash=%s",
        $chain,$tx
    ));
}

try {
    tnCheck(wp_get_environment_type()==='staging',
        'Testnet acceptance requires dedicated staging.');
    tnCheck(getenv('CPC_TESTNET_ACK')==='TEST_TOKENS_ONLY',
        'Missing explicit test-token-only acknowledgement.');
    tnCheck(class_exists('WooCommerce')&&class_exists('SF_Crypto_Pay_Invoice_Service')
        &&class_exists('SF_Crypto_Pay_Payment_Service')&&class_exists('SF_Crypto_Pay_Core_Bridge')
        &&class_exists('SF_Crypto_Pay_Core_Application')
        &&SF_Crypto_Pay_Core_Application::available(),
        'Core-backed Woo adapter not available.');

    $mode=strtolower(trim((string)(getenv('CPC_TRON_TESTNET_MODE')?:'')));
    tnCheck(in_array($mode,['nile','shasta'],true),'Only Nile or Shasta testnet permitted.');
    $api=$mode==='nile'?'https://nile.trongrid.io':'https://api.shasta.trongrid.io';
    $chain=$mode==='nile'?'TRON_NILE':'TRON_SHASTA';
    $action=$argv[1]??'';
    $key='cpc_tron_'.$mode.'_testnet_acceptance_v1';
    tnCheck(get_option('cpc_live_tron_acceptance_v1',false)===false,
        'A mainnet acceptance record is present; refusing testnet on this database.');

    $contract=trim((string)(getenv('CPC_TRON_TESTNET_CONTRACT')?:''));
    $contractHex=\CryptoPaymentCore\Tron\AddressCodec::normalizeToHex($contract);
    tnCheck($contractHex!==''&&$contractHex!=='41a614f803b6fd780986a42c78ec9c7f77e6ded13c',
        'A valid non-mainnet public TRC20 contract is required.');
    $record=get_option($key,false);

    if($action==='prepare'){
        tnCheck($record===false,'One acceptance invoice per isolated testnet DB. Do not reset.');
        $receiver=trim((string)(getenv('CPC_TRON_RECEIVER')?:''));
        $receiverHex=\CryptoPaymentCore\Tron\AddressCodec::normalizeToHex($receiver);
        tnCheck($receiverHex!=='','Invalid public receiver.');
        [$decimal,$amountRaw]=tnRawAmount(trim((string)(getenv('CPC_TRON_AMOUNT_USDT')?:'')));
        // No invoice or setting write unless chain's deployed test-USDT contract responds.
        tnTokenProof($api,$contract,$receiver);
        sf_crypto_pay_activate();
        $old=get_option('woocommerce_spatial_flow_crypto_settings',[]);
        tnCheck(is_array($old),'Woo gateway configuration unreadable.');
        update_option('woocommerce_spatial_flow_crypto_settings',array_merge($old,[
            'enabled'=>'yes','tron_network_mode'=>$mode,
            'receiver_address'=>$receiver,'trongrid_api_base'=>$api,
            'nile_usdt_contract'=>$mode==='nile'?$contract:($old['nile_usdt_contract']??''),
            'shasta_usdt_contract'=>$mode==='shasta'?$contract:($old['shasta_usdt_contract']??''),
            'trongrid_api_key'=>'','expiry_minutes'=>'60',
            'project2_workspace_enabled'=>'yes','sandbox_mode'=>'no',
        ]));
        tnGateway($mode,$api,$contractHex,$receiverHex);
        $order=wc_create_order();
        tnCheck($order instanceof WC_Order,'Woo order creation failed.');
        $order->set_currency('USD');
        $order->set_payment_method('spatial_flow_crypto');
        $order->set_status('on-hold');
        $order->set_billing_email('testnet-acceptance@example.invalid');
        $order->set_total($decimal);
        $order->save();
        $result=SF_Crypto_Pay_Invoice_Service::create_or_reuse($order);
        tnCheck(!is_wp_error($result)&&is_array($result)
            &&!empty($result['created'])&&isset($result['invoice']),
            'Failed to create Core-backed Woo invoice.');
        $invoice=$result['invoice'];
        tnCheck((string)$invoice->chain_code===$chain
            &&(string)$invoice->token_code==='USDT'
            &&(string)$invoice->status==='waiting_payment'
            &&(string)$invoice->expected_amount_raw===$amountRaw
            &&\CryptoPaymentCore\Tron\AddressCodec::normalizeToHex(
                (string)$invoice->receiver_address)===$receiverHex,
            'New invoice chain/token/amount/receiver mismatch.');
        $created=(string)$invoice->created_at;
        tnCheck(strtotime($created.' UTC')!==false
            &&abs(time()-strtotime($created.' UTC'))<180,'Invoice clock mismatch.');
        $record=[
            'stage'=>'awaiting_testnet_transfer','network'=>$mode,'chain'=>$chain,
            'provider'=>$api,'token_contract_hex'=>$contractHex,'receiver_hex'=>$receiverHex,
            'amount_raw'=>$amountRaw,'order_id'=>$order->get_id(),
            'invoice_id'=>(string)$invoice->invoice_id,'created_at_utc'=>$created,
            'expires_at_utc'=>(string)$invoice->expires_at,
        ];
        tnCheck(add_option($key,$record,'',false),'Cannot persist immutable testnet receipt.');
        tnEmit(['ok'=>true,'stage'=>'testnet_invoice_prepared','network'=>$mode,
            'chain_code'=>$chain,'token_contract'=>$contract,'token_decimals'=>6,
            'order_id'=>$order->get_id(),'invoice_id'=>$record['invoice_id'],
            'receiver'=>$receiver,'amount_usdt'=>$decimal,'amount_raw'=>$amountRaw,
            'created_at_utc'=>$created,'expires_at_utc'=>$record['expires_at_utc'],
            'funds_sent_by_script'=>false,'next'=>'Run preflight then transfer only same-network free TEST USDT manually.']);
    } elseif($action==='preflight'||$action==='settle'){
        tnCheck(is_array($record)
            &&in_array($record['stage']??'', ['awaiting_testnet_transfer','settled'],true),
            'No valid testnet acceptance invoice exists.');
        tnCheck(($record['network']??'')===$mode
            &&($record['chain']??'')===$chain
            &&($record['provider']??'')===$api
            &&($record['token_contract_hex']??'')===$contractHex,
            'Immutable acceptance network/provider/token changed.');
        $order=wc_get_order((int)$record['order_id']);
        $invoice=SF_Crypto_Pay_Invoice_Service::get_invoice(
            (string)$record['invoice_id'],(int)$record['order_id']);
        tnCheck($order instanceof WC_Order&&is_object($invoice)
            &&(string)$invoice->invoice_id===(string)$record['invoice_id']
            &&(int)$invoice->order_id===(int)$record['order_id']
            &&(string)$invoice->chain_code===$chain
            &&(string)$invoice->token_code==='USDT'
            &&(string)$invoice->created_at===(string)$record['created_at_utc']
            &&(string)$invoice->expires_at===(string)$record['expires_at_utc']
            &&(string)$invoice->expected_amount_raw===(string)$record['amount_raw']
            &&\CryptoPaymentCore\Tron\AddressCodec::normalizeToHex(
                (string)$invoice->receiver_address)===(string)$record['receiver_hex'],
            'Original testnet invoice identity was modified.');
        tnGateway($mode,$api,$contractHex,(string)$record['receiver_hex']);
        if($action==='preflight'){
            tnCheck(($record['stage']??'')==='awaiting_testnet_transfer'
                &&!$order->is_paid()&&$order->has_status('on-hold')
                &&$order->get_currency()==='USD'
                &&$order->get_payment_method()==='spatial_flow_crypto'
                &&(string)$invoice->status==='waiting_payment'
                &&(string)$invoice->tx_hash==='',
                'Testnet invoice has already progressed or differs; DO NOT SEND.');
            [$total,$raw]=tnRawAmount((string)$order->get_total());
            tnCheck($raw===(string)$record['amount_raw'],'Woo amount differs; DO NOT SEND.');
            $now=time();
            $created=strtotime($record['created_at_utc'].' UTC');
            $expiry=strtotime($record['expires_at_utc'].' UTC');
            tnCheck($created!==false&&$expiry!==false&&$created<=$now
                &&$expiry-$now>=900,'Expired/nearly expired invoice; DO NOT SEND.');
            tnCheck(tnLedger($chain,'')===0,'Unexpected empty tx ledger claim.');
            global $wpdb;
            $claims=(int)$wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}sf_crypto_transactions WHERE invoice_id=%s AND order_id=%d",
                $record['invoice_id'],$record['order_id']));
            tnCheck($claims===0,'Existing invoice ledger claim; DO NOT SEND.');
            tnTokenProof($api,$contract,
                \CryptoPaymentCore\Tron\AddressCodec::hexToBase58Check($record['receiver_hex']));
            tnEmit(['ok'=>true,'stage'=>'testnet_pre_send_gate_pass',
                'network'=>$mode,'chain_code'=>$chain,'token_contract'=>$contract,
                'receiver'=>\CryptoPaymentCore\Tron\AddressCodec::hexToBase58Check($record['receiver_hex']),
                'order_id'=>$order->get_id(),'invoice_id'=>$record['invoice_id'],
                'amount_usdt'=>$total,'amount_raw'=>$raw,
                'seconds_remaining'=>$expiry-$now,'ledger_claims'=>0,
                'mainnet'=>false,'wallet_ownership_verified_by_script'=>false,
                'funds_sent_by_script'=>false]);
        } else {
            $tx=strtolower(trim((string)(getenv('CPC_TRON_TX_HASH')?:'')));
            tnCheck(preg_match('/^[a-f0-9]{64}$/D',$tx)===1,'Confirmed public TRON hash required.');
            tnTokenProof($api,$contract,
                \CryptoPaymentCore\Tron\AddressCodec::hexToBase58Check($record['receiver_hex']));
            $verifier=SF_Crypto_Pay_Core_Bridge::create_chain_verifier($chain,'USDT');
            tnCheck($verifier instanceof \CryptoPaymentCore\Chain\ChainVerifier,
                'Current Core testnet chain verifier unavailable.');
            $proof=$verifier->verify(new \CryptoPaymentCore\Chain\VerificationRequest(
                $tx,(string)$invoice->receiver_address,(string)$invoice->expected_amount_raw,
                (string)$record['created_at_utc']));
            tnCheck($proof->isOk(),'Actual testnet transfer rejected by Core verifier: '.($proof->code()??'unknown'));
            $data=$proof->toArray();
            $block=strtotime((string)($data['block_timestamp']??'').' UTC');
            $created=strtotime($record['created_at_utc'].' UTC');
            $expiry=strtotime($record['expires_at_utc'].' UTC');
            tnCheck($block!==false&&$created!==false&&$expiry!==false
                &&$block >= $created&&$block <= $expiry,
                'Actual transfer block time outside original invoice; no Woo write.');
            $first=SF_Crypto_Pay_Payment_Service::verify_and_settle($order,$invoice,$tx);
            $result=tnResult($first);
            tnCheck($result['ok'],'Core Woo refused testnet settlement: '.$result['code']);
            tnCheck(wc_get_order($order->get_id())->is_paid(),'Woo order not paid after Core settlement.');
            tnCheck(tnLedger($chain,$tx)===1,'Incorrect testnet transaction claim count.');
            global $wpdb;
            $ledger=$wpdb->get_row($wpdb->prepare(
                "SELECT invoice_id,order_id,block_timestamp,amount_raw FROM {$wpdb->prefix}sf_crypto_transactions WHERE chain_code=%s AND tx_hash=%s",
                $chain,$tx),ARRAY_A);
            tnCheck(is_array($ledger)
                &&(string)$ledger['invoice_id']===$record['invoice_id']
                &&(int)$ledger['order_id']===(int)$record['order_id']
                &&strtotime((string)$ledger['block_timestamp'].' UTC') >= $created,
                'Ledger receipt does not belong to original testnet invoice/time.');
            $fresh=SF_Crypto_Pay_Invoice_Service::get_invoice(
                $record['invoice_id'],(int)$record['order_id']);
            tnCheck(is_object($fresh)&&(string)$fresh->status==='paid_confirmed',
                'Testnet invoice not paid_confirmed.');
            $again=SF_Crypto_Pay_Payment_Service::verify_and_settle(
                wc_get_order($order->get_id()),$fresh,$tx);
            tnCheck(tnResult($again)['ok']&&tnLedger($chain,$tx)===1,
                'Same-hash replay not idempotent.');
            $record['stage']='settled';
            $record['transaction_hash']=$tx;
            update_option($key,$record,false);
            tnEmit(['ok'=>true,'stage'=>'real_testnet_transfer_settled',
                'network'=>$mode,'chain_code'=>$chain,'order_id'=>$order->get_id(),
                'invoice_id'=>$record['invoice_id'],'tx_hash'=>$tx,
                'invoice_status'=>$fresh->status,'woo_paid'=>true,
                'tx_claims'=>1,'exact_replay_idempotent'=>true,
                'mainnet_verified'=>false,'funds_sent_by_script'=>false]);
        }
    } else {
        throw new RuntimeException('Usage: php tests/live/woo-tron-testnet.php prepare|preflight|settle');
    }
} catch(Throwable $e){
    fwrite(STDERR,'CPC_WOO_TRON_TESTNET_ERROR='.$e->getMessage().PHP_EOL);
    exit(1);
}
