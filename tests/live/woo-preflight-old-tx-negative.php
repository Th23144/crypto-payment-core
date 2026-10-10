<?php
/**
 * Negative-only CI fixture: transaction block time predates the actual staging
 * invoice by one minute. The legacy Core verifier has 5 minutes of tolerance,
 * but merchant-funded acceptance must reject BEFORE a state write.
 *
 * NEVER use this fixture to pass a positive live-money acceptance.
 */
declare(strict_types=1);
$root = getenv('CPC_WP_ROOT');
if (!$root || !is_readable($root.'/wp-load.php')) {
    fwrite(STDERR,"Missing real staging WP root\n"); exit(2);
}
require_once $root.'/wp-load.php';
$record=get_option('cpc_live_tron_acceptance_v1',false);
if (!is_array($record)||($record['stage']??'')!=='awaiting_real_transfer') {
    fwrite(STDERR,"No real pending test invoice found\n");exit(2);
}
$past=(strtotime((string)$record['created_at_utc'].' UTC')-60)*1000;
$event=[
    'event_name'=>'Transfer',
    'contract_address'=>'41a614f803b6fd780986a42c78ec9c7f77e6ded13c',
    'result'=>[
        'from'=>'411111111111111111111111111111111111111111',
        'to'=>(string)$record['receiver_hex'],
        'value'=>(string)$record['expected_amount_raw'],
    ],
    'block_number'=>76543210,
    'block_timestamp'=>$past,
];
add_filter('pre_http_request',static function($pre,$args,$url)use($event){
    if(strpos((string)$url,'/v1/transactions/')!==false &&
       strpos((string)$url,'/events')!==false) {
        return [
            'headers'=>['content-type'=>'application/json'],
            'body'=>wp_json_encode(['data'=>[$event]]),
            'response'=>['code'=>200,'message'=>'OK'],
            'cookies'=>[],'filename'=>null,
        ];
    }
    throw new RuntimeException('Unexpected outbound network call during negative-only fixture');
},10,3);
putenv('CPC_TRON_TX_HASH='.str_repeat('e',64));
$argv=[__FILE__,'settle'];
require __DIR__.'/woo-tron-payment.php';
