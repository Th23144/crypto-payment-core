<?php
/**
 * CI-ONLY MU-plugin: stub ONLY read-only TRC20 metadata queries for controlled
 * negative / persistence tests. This is NOT testnet transaction evidence.
 * Install exclusively inside ephemeral GitHub Actions WordPress containers.
 * Never package with the actual Woo plugin or install on operator staging.
 */
if (!defined('ABSPATH') || !function_exists('wp_get_environment_type')
    || wp_get_environment_type() !== 'staging') {
    return;
}
// The acceptance harness runs via plain PHP (not WP-CLI); the disposable
// fixture must load on normal WordPress bootstrap inside the CI container.
if (!defined('CPC_CI_TESTNET_METADATA_ONLY')) define('CPC_CI_TESTNET_METADATA_ONLY', true);
add_filter('pre_http_request', static function ($pre, $args, $url) {
    if (!in_array($url, [
        'https://nile.trongrid.io/wallet/triggerconstantcontract',
        'https://api.shasta.trongrid.io/wallet/triggerconstantcontract',
    ], true)) {
        return $pre;
    }
    $request=json_decode((string)($args['body']??''),true);
    $method=(string)($request['function_selector']??'');
    if ($method==='decimals()') {
        $result=str_pad('6',64,'0',STR_PAD_LEFT);
    } elseif ($method==='symbol()') {
        $result=str_pad('20',64,'0',STR_PAD_LEFT)
            .str_pad('4',64,'0',STR_PAD_LEFT)
            .str_pad(bin2hex('USDT'),64,'0',STR_PAD_RIGHT);
    } else {
        return $pre;
    }
    return [
        'headers'=>[],
        'body'=>wp_json_encode(['result'=>['result'=>true],'constant_result'=>[$result]]),
        'response'=>['code'=>200,'message'=>'OK'],
        'cookies'=>[],
    ];
},10,3);
