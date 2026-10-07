<?php
require_once dirname(__DIR__, 2) . '/autoload.php';

use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Database\SqliteDatabase;
use CryptoPaymentCore\Tron\AddressCodec as TronAddressCodec;

$base = rtrim(getenv('SMOKE_API_BASE') ?: 'http://payment-api:8080', '/');
$receiverBase = rtrim(getenv('SMOKE_WEBHOOK_RECEIVER_BASE') ?: 'http://webhook-receiver:8091', '/');
$key = getenv('CPC_API_KEY') ?: '';

function request_json(string $method, string $url, ?array $body = null, array $headers = []): array {
    $lines = ['Accept: application/json'];
    foreach ($headers as $k=>$v) $lines[] = $k . ': ' . $v;
    if ($body !== null) $lines[] = 'Content-Type: application/json';
    $ctx = stream_context_create(['http'=>[
        'method'=>$method,
        'header'=>implode("\r\n", $lines),
        'content'=>$body === null ? '' : json_encode($body, JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),
        'timeout'=>5,
        'ignore_errors'=>true,
    ]]);
    $raw = @file_get_contents($url, false, $ctx);
    $status = 0;
    foreach (($http_response_header ?? []) as $line) if (preg_match('#^HTTP/\S+\s+(\d{3})#',$line,$m)) {$status=(int)$m[1];break;}
    try {
        $decoded = $raw === false || $raw === '' ? [] : json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        throw new RuntimeException('Non-JSON HTTP response from '.$url.': '.substr((string)$raw,0,1000),0,$e);
    }
    return [$status, $decoded];
}
function request_raw(string $method, string $url, ?string $body = null, array $headers = []): array {
    $lines = ['Accept: */*'];
    foreach ($headers as $k=>$v) $lines[] = $k . ': ' . $v;
    $ctx = stream_context_create(['http'=>[
        'method'=>$method,
        'header'=>implode("\r\n", $lines),
        'content'=>$body ?? '',
        'timeout'=>5,
        'ignore_errors'=>true,
    ]]);
    $raw = @file_get_contents($url, false, $ctx);
    $status = 0;
    $normalized = [];
    foreach (($http_response_header ?? []) as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#',$line,$m)) {$status=(int)$m[1];continue;}
        $pos=strpos($line,':');
        if($pos!==false)$normalized[strtolower(trim(substr($line,0,$pos)))]=trim(substr($line,$pos+1));
    }
    return [$status,$raw===false?'':$raw,$normalized];
}
function assert_same(mixed $e, mixed $a, string $name): void {
    if ($e !== $a) throw new RuntimeException($name . ': expected ' . var_export($e,true) . ', got ' . var_export($a,true));
    echo "PASS  {$name}\n";
}
function assert_true(bool $v, string $name): void { assert_same(true, $v, $name); }

[$status,$health] = request_json('GET',$base.'/health');
assert_same(200,$status,'Docker API health responds');
assert_same(true,$health['ok'] ?? false,'Docker API health payload');
[$status] = request_json('GET',$base.'/v1/payments/nope');
assert_same(401,$status,'Docker API enforces Bearer auth');

$auth=['Authorization'=>'Bearer '.$key,'Idempotency-Key'=>'smoke-order-1'];
$body=[
    'external_reference'=>'smoke_order_1','chain'=>'TRON','token'=>'USDT','token_decimals'=>6,
    'expected_amount_raw'=>'12500000','receiver_address'=>'412222222222222222222222222222222222222222',
    'fiat_currency'=>'USD','fiat_amount'=>'12.50',
];
[$status,$created]=request_json('POST',$base.'/v1/payments',$body,$auth);
assert_same(201,$status,'Docker API creates payment');
$paymentId=(string)($created['data']['id'] ?? '');
assert_true($paymentId!=='','created payment has id');
[$status,$replay]=request_json('POST',$base.'/v1/payments',$body,$auth);
assert_same(200,$status,'Docker API idempotency replay');
assert_same($paymentId,(string)($replay['data']['id'] ?? ''),'idempotency replay returns same payment');

[$status,$settled]=request_json('POST',$base.'/v1/payments/'.$paymentId.'/transactions',['transaction_hash'=>str_repeat('a',64)],['Authorization'=>'Bearer '.$key]);
assert_same(200,$status,'Docker API submits TRON transaction through mock provider');
assert_same('paid_confirmed',(string)($settled['data']['status'] ?? ''),'Docker API settles payment');
[$status,$loaded]=request_json('GET',$base.'/v1/payments/'.$paymentId,null,['Authorization'=>'Bearer '.$key]);
assert_same(200,$status,'Docker API reloads persisted payment');
assert_same('paid_confirmed',(string)($loaded['data']['status'] ?? ''),'persisted payment remains confirmed');



[$status,$quote]=request_json('POST',$base.'/v1/quotes',[
    'chain'=>'TRON','asset'=>'USDT','fiat_currency'=>'USD','fiat_amount'=>'12.50',
],['Authorization'=>'Bearer '.$key,'Idempotency-Key'=>'smoke-quote-1']);
assert_same(201,$status,'Docker API creates locked multi-source quote');
$quoteId=(string)($quote['data']['id']??'');
assert_true($quoteId!=='','locked quote has id');
assert_same('1',(string)($quote['data']['fiat_per_asset_rate']??''),'quote median rejects outlier price');
assert_same('12500000',(string)($quote['data']['expected_amount_raw']??''),'quote converts fiat to exact raw amount');
assert_same(2,count($quote['data']['sources']??[]),'quote keeps independent source quorum');
assert_same(1,count($quote['data']['rejected_sources']??[]),'quote records rejected outlier');

[$status,$quoteReplay]=request_json('POST',$base.'/v1/quotes',[
    'chain'=>'TRON','asset'=>'USDT','fiat_currency'=>'USD','fiat_amount'=>'12.50',
],['Authorization'=>'Bearer '.$key,'Idempotency-Key'=>'smoke-quote-1']);
assert_same(200,$status,'Docker quote creation is idempotent');
assert_same($quoteId,(string)($quoteReplay['data']['id']??''),'quote replay returns same locked snapshot');

[$status,$quotedPayment]=request_json('POST',$base.'/v1/payments',[
    'external_reference'=>'smoke_quoted_order_1','chain'=>'TRON','asset'=>'USDT',
    'quote_id'=>$quoteId,
    'receiver_address'=>'412222222222222222222222222222222222222222',
],['Authorization'=>'Bearer '.$key,'Idempotency-Key'=>'smoke-quoted-payment-1']);
assert_same(201,$status,'Docker API creates payment from quote without caller crypto math');
$quotedPaymentId=(string)($quotedPayment['data']['id']??'');
assert_same($quoteId,(string)($quotedPayment['data']['invoice']['quote_id']??''),'payment persists quote provenance');
assert_same('12500000',(string)($quotedPayment['data']['invoice']['expected_amount_raw']??''),'payment inherits locked quote amount');

[$status,$checkout]=request_json('POST',$base.'/v1/checkout-sessions',[
    'payment_id'=>$quotedPaymentId,'label'=>'Smoke Store','message'=>'Complete payment','ttl_seconds'=>120,
],['Authorization'=>'Bearer '.$key,'Idempotency-Key'=>'smoke-checkout-1']);
assert_same(201,$status,'Docker API creates public checkout session');
$checkoutToken=(string)($checkout['data']['public_token']??'');
assert_true(strlen($checkoutToken)>=32,'checkout session has high-entropy public token');
assert_same('/public/checkout-sessions/'.$checkoutToken,(string)($checkout['data']['public_path']??''),'checkout response exposes relative public path');

[$browserStatus,$browserHtml,$browserHeaders]=request_raw('GET',$base.'/checkout/'.$checkoutToken);
assert_same(200,$browserStatus,'first-party browser checkout loads without Bearer auth');
assert_same('no-store, max-age=0',$browserHeaders['cache-control']??'','browser checkout disables caching');
assert_same('no-referrer',$browserHeaders['referrer-policy']??'','browser checkout suppresses referrer leakage');
assert_true(str_contains($browserHeaders['content-security-policy']??'',"default-src 'none'"),'browser checkout ships strict CSP');
assert_same(false,str_contains($browserHtml,$checkoutToken),'browser checkout HTML does not echo capability token');
assert_same(false,str_contains($browserHtml,'https://'),'browser checkout HTML has no third-party resource URL');
assert_true(str_contains($browserHtml,'/assets/vendor/qrcodegen.min.js'),'browser checkout uses local QR encoder');
[$assetStatus,$checkoutJs]=request_raw('GET',$base.'/assets/checkout.js');
assert_same(200,$assetStatus,'browser checkout JavaScript is served locally');
assert_true(str_contains($checkoutJs,'/public/checkout-sessions/'),'browser checkout polls same-origin public state');
assert_true(str_contains($checkoutJs,'normalizeWalletLaunches'),'browser checkout validates vendor launch options before rendering');
[$assetStatus,$qrJs]=request_raw('GET',$base.'/assets/vendor/qrcodegen.min.js');
assert_same(200,$assetStatus,'QR encoder is served locally');
assert_true(str_contains($qrJs,'qrcodegen'),'local QR encoder payload is present');

[$status,$publicCheckout]=request_json('GET',$base.'/public/checkout-sessions/'.$checkoutToken);
assert_same(200,$status,'public checkout loads without Bearer auth');
assert_same('open',(string)($publicCheckout['data']['status']??''),'public checkout starts open');
assert_same('address_only',(string)($publicCheckout['data']['payment_request']['uri_standard']??''),'TRON checkout remains conservative address-only');
assert_same('TD5gsCwxykWsLN9aPrq2TAfNjByuZKYp4E',(string)($publicCheckout['data']['payment_request']['qr_payload']??''),'public checkout carries QR-ready address payload');
assert_same('trust_wallet',(string)($publicCheckout['data']['payment_request']['wallet_launches'][0]['id']??''),'TRON checkout exposes reviewed Trust Wallet vendor launch separately');
assert_same(
    'https://link.trustwallet.com/send?asset=c195_tTR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t&address=TD5gsCwxykWsLN9aPrq2TAfNjByuZKYp4E&amount=12.5',
    (string)($publicCheckout['data']['payment_request']['wallet_launches'][0]['url']??''),
    'Trust Wallet launch uses UAI and display-safe TRON address'
);
assert_same(false,array_key_exists('public_token',$publicCheckout['data']??[]),'public checkout does not echo capability token');
assert_same(false,array_key_exists('payment_id',$publicCheckout['data']??[]),'public checkout hides internal payment id');

[$status,$quotedSettled]=request_json('POST',$base.'/v1/payments/'.$quotedPaymentId.'/transactions',[
    'transaction_hash'=>str_repeat('b',64),
],['Authorization'=>'Bearer '.$key]);
assert_same(200,$status,'quoted payment settles through normal verifier');

[$status,$publicCompleted]=request_json('GET',$base.'/public/checkout-sessions/'.$checkoutToken);
assert_same(200,$status,'public checkout remains queryable after settlement');
assert_same('completed',(string)($publicCompleted['data']['status']??''),'public checkout reflects completed payment');
assert_same([],$publicCompleted['data']['payment_request']['wallet_launches']??null,'completed checkout disables vendor wallet launches');
assert_same(null,$publicCompleted['data']['payment_request']['qr_payload']??null,'completed checkout disables QR payload');

[$status,$quoteState]=request_json('GET',$base.'/v1/quotes/'.$quoteId,null,['Authorization'=>'Bearer '.$key]);
assert_same(200,$status,'Docker API reloads persisted quote');
assert_same('consumed',(string)($quoteState['data']['status']??''),'quote becomes consumed after payment creation');
assert_same($quotedPaymentId,(string)($quoteState['data']['consumed_payment_id']??''),'quote is bound to exact payment');

[$status,$quoteReuse]=request_json('POST',$base.'/v1/payments',[
    'external_reference'=>'smoke_quoted_order_2','chain'=>'TRON','asset'=>'USDT',
    'quote_id'=>$quoteId,
    'receiver_address'=>'412222222222222222222222222222222222222222',
],['Authorization'=>'Bearer '.$key,'Idempotency-Key'=>'smoke-quoted-payment-2']);
assert_same(409,$status,'Docker API prevents quote reuse across payments');
assert_same('quote_already_consumed',(string)($quoteReuse['error']['code']??''),'quote reuse failure is explicit');

$poolAddress='413333333333333333333333333333333333333333';
[$status,$registered]=request_json('POST',$base.'/v1/receiving-addresses',[
    'chain'=>'TRON','asset'=>'USDT','address'=>$poolAddress,'label'=>'smoke-inventory-1',
],['Authorization'=>'Bearer '.$key]);
assert_same(201,$status,'Docker API registers receiving-address inventory');
assert_same('available',(string)($registered['data']['status']??''),'registered address starts available');

$pooledBody=[
    'external_reference'=>'smoke_pool_order_1','chain'=>'TRON','asset'=>'USDT',
    'expected_amount_raw'=>'1000000',
    'fiat_currency'=>'USD','fiat_amount'=>'1.00',
    'payment_policy'=>['expires_in_seconds'=>60],
];
[$status,$pooled]=request_json('POST',$base.'/v1/payments',$pooledBody,[
    'Authorization'=>'Bearer '.$key,'Idempotency-Key'=>'smoke-pool-order-1',
]);
assert_same(201,$status,'Docker API allocates receiving-address inventory');
$pooledPaymentId=(string)($pooled['data']['id']??'');
assert_same(TronAddressCodec::formatForDisplay($poolAddress),(string)($pooled['data']['invoice']['receiver_address']??''),'pooled payment receives allocated address');

$noAddressBody=$pooledBody;
$noAddressBody['external_reference']='smoke_pool_order_2';
[$status,$noAddress]=request_json('POST',$base.'/v1/payments',$noAddressBody,[
    'Authorization'=>'Bearer '.$key,'Idempotency-Key'=>'smoke-pool-order-2',
]);
assert_same(409,$status,'assigned receiving address is not reused');
assert_same('receiving_address_unavailable',(string)($noAddress['error']['code']??''),'inventory exhaustion is explicit');

[$status,$bulkInventory]=request_json('POST',$base.'/v1/receiving-addresses/bulk',[
    'chain'=>'TRON','asset'=>'USDT','addresses'=>[
        ['address'=>'414444444444444444444444444444444444444444','label'=>'smoke-bulk-1'],
        ['address'=>'415555555555555555555555555555555555555555','label'=>'smoke-bulk-2'],
    ],
],['Authorization'=>'Bearer '.$key]);
assert_same(201,$status,'Docker API bulk-imports replenishment addresses');
assert_same(2,(int)($bulkInventory['data']['created']??0),'bulk replenishment creates two new addresses');
assert_same(2,(int)($bulkInventory['data']['inventory']['available']??-1),'bulk response exposes replenished available count');

[$status,$inventorySummary]=request_json('GET',$base.'/v1/receiving-addresses/summary',null,['Authorization'=>'Bearer '.$key]);
assert_same(200,$status,'Docker API exposes receiving-address inventory summary');
assert_same(2,(int)($inventorySummary['data'][0]['available']??-1),'inventory summary reflects available replenishment');
assert_same(1,(int)($inventorySummary['data'][0]['assigned']??-1),'inventory summary preserves assigned address count');

[$status,$inventoryExport]=request_json('GET',$base.'/v1/receiving-addresses/export',null,['Authorization'=>'Bearer '.$key]);
assert_same(200,$status,'Docker API exports receiving-address audit snapshot');
assert_same(1,(int)($inventoryExport['data']['version']??0),'inventory export is versioned');
assert_same(3,count($inventoryExport['data']['addresses']??[]),'inventory export includes assigned and available rows');

$config=RuntimeConfig::fromEnvironment(dirname(__DIR__,3));
$config->assertSafe();
$db=new SqliteDatabase($config->databasePath);$db->migrate();
$db->pdo->prepare("UPDATE payments SET expires_at=:e, grace_period_seconds=0 WHERE payment_id=:p")
    ->execute([':e'=>'2020-01-01T00:00:00+00:00',':p'=>$pooledPaymentId]);
$expiryCmd=escapeshellarg(PHP_BINARY).' '.escapeshellarg(dirname(__DIR__,2).'/bin/expire-payments.php').' 500';
$expiryRaw=shell_exec($expiryCmd);
if(!is_string($expiryRaw)||trim($expiryRaw)==='')throw new RuntimeException('Expiry worker produced no output.');
$expiryStats=json_decode($expiryRaw,true,64,JSON_THROW_ON_ERROR);
assert_true(((int)($expiryStats['expired']??0))>=1,'expiry worker transitions unattended payment');
[$status,$expiredPayment]=request_json('GET',$base.'/v1/payments/'.$pooledPaymentId,null,['Authorization'=>'Bearer '.$key]);
assert_same(200,$status,'expired pooled payment remains queryable');
assert_same('expired',(string)($expiredPayment['data']['status']??''),'expired worker state is persisted');


$root=dirname(__DIR__,3);
$runWorker=static function() use ($root): array {
    $cmd=escapeshellarg(PHP_BINARY).' '.escapeshellarg($root.'/runtime/bin/dispatch-webhooks.php').' 10';
    $raw=shell_exec($cmd);
    if (!is_string($raw) || trim($raw)==='') throw new RuntimeException('Webhook worker produced no output.');
    return json_decode($raw,true,64,JSON_THROW_ON_ERROR);
};
$first=$runWorker();
assert_same(2,$first['failed'],'first webhook deliveries intentionally fail');
$row=$db->pdo->query("SELECT * FROM outbox_events WHERE attempts>0 AND delivered_at IS NULL ORDER BY id ASC LIMIT 1")->fetch();
assert_true(is_array($row),'failed webhook leaves a durable pending outbox row');
assert_same(1,(int)$row['attempts'],'failed webhook increments attempts');
assert_true(!empty($row['next_attempt_at']),'failed webhook schedules backoff');
$db->pdo->exec("UPDATE outbox_events SET next_attempt_at=NULL WHERE delivered_at IS NULL");
$second=$runWorker();
assert_same(2,$second['delivered'],'webhook retries recover');
$row=$db->pdo->query('SELECT * FROM outbox_events WHERE id='.(int)$row['id'])->fetch();
assert_true(!empty($row['delivered_at']),'recovered webhook is marked delivered');

[$status,$received]=request_json('GET',$receiverBase.'/received');
assert_same(200,$status,'webhook receiver exposes smoke audit');
$requests=$received['requests'] ?? [];
assert_true(count($requests)>=4,'webhook receiver saw failure and recovery attempts');
foreach($requests as $entry) assert_same(true,(bool)($entry['valid_signature']??false),'webhook receiver validates HMAC signature');

echo "\nM4 DOCKER SMOKE PASSED\n";
