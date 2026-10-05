<?php
require_once dirname(__DIR__, 2) . '/core/autoload.php';

use CryptoPaymentCore\Chain\VerificationRequest;
use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Http\HttpClientException;
use CryptoPaymentCore\Http\HttpResponse;
use CryptoPaymentCore\Payment\VerificationDisposition;
use CryptoPaymentCore\Payment\VerificationPolicy;
use CryptoPaymentCore\Chain\VerificationResult;
use CryptoPaymentCore\Support\DecimalInteger;
use CryptoPaymentCore\Token\UsdtAmount;
use CryptoPaymentCore\Tron\AddressCodec;
use CryptoPaymentCore\Tron\TronGridUsdtVerifier;
use CryptoPaymentCore\Tron\TronNetworkConfig;

final class QueueHttpClient implements HttpClient {
    public array $gets = array();
    public array $posts = array();
    public array $getQueue = array();
    public array $postQueue = array();

    public function get(string $url, array $headers = array(), int $timeoutSeconds = 20): HttpResponse {
        $this->gets[] = compact('url', 'headers', 'timeoutSeconds');
        if (!$this->getQueue) throw new HttpClientException('No GET response queued');
        $next = array_shift($this->getQueue);
        if ($next instanceof Throwable) throw $next;
        return $next;
    }

    public function postJson(string $url, array $payload, array $headers = array(), int $timeoutSeconds = 20): HttpResponse {
        $this->posts[] = compact('url', 'payload', 'headers', 'timeoutSeconds');
        if (!$this->postQueue) throw new HttpClientException('No POST response queued');
        $next = array_shift($this->postQueue);
        if ($next instanceof Throwable) throw $next;
        return $next;
    }
}

final class CoreSuite {
    private int $passed = 0;
    private int $failed = 0;
    public function run(string $name, callable $fn): void {
        try { $fn($this); $this->passed++; echo "PASS  {$name}\n"; }
        catch (Throwable $e) { $this->failed++; echo "FAIL  {$name}\n      {$e->getMessage()}\n"; }
    }
    public function same($expected, $actual, string $message = ''): void {
        if ($expected !== $actual) throw new RuntimeException(($message ? $message . ' — ' : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
    public function true($actual): void { $this->same(true, $actual); }
    public function finish(): int { echo "\n{$this->passed} passed, {$this->failed} failed\n"; return $this->failed ? 1 : 0; }
}

function response(array $payload, int $status = 200): HttpResponse { return new HttpResponse($status, json_encode($payload, JSON_UNESCAPED_SLASHES)); }
function event(array $overrides = array()): array {
    $base = array(
        'event_name' => 'Transfer',
        'contract_address' => '41a614f803b6fd780986a42c78ec9c7f77e6ded13c',
        'result' => array('from' => '411111111111111111111111111111111111111111', 'to' => '412222222222222222222222222222222222222222', 'value' => '12500000'),
        'block_number' => 76543210,
        'block_timestamp' => 1789920000000,
    );
    foreach ($overrides as $key => $value) $base[$key] = ($key === 'result' && is_array($value)) ? array_merge($base[$key], $value) : $value;
    return $base;
}
function txlog(string $to = '2222222222222222222222222222222222222222', string $contract = 'a614f803b6fd780986a42c78ec9c7f77e6ded13c', string $amountHex = 'bebc20'): array {
    return array('address' => $contract, 'topics' => array(
        'ddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef',
        str_repeat('0', 24) . '1111111111111111111111111111111111111111',
        str_repeat('0', 24) . $to,
    ), 'data' => str_pad($amountHex, 64, '0', STR_PAD_LEFT));
}
function verifier(QueueHttpClient $http): TronGridUsdtVerifier {
    return new TronGridUsdtVerifier($http, new TronNetworkConfig('https://api.trongrid.io', 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t'));
}
function request(string $expected = '12500000', ?string $created = null): VerificationRequest {
    return new VerificationRequest(str_repeat('a', 64), '412222222222222222222222222222222222222222', $expected, $created);
}

$s = new CoreSuite();
$s->run('core has no WordPress/WooCommerce dependency', function ($t) { $t->same(false, function_exists('get_option')); $t->same(false, class_exists('WC_Order')); });
$s->run('address codec matches TRON mainnet USDT contract', function ($t) { $t->same('41a614f803b6fd780986a42c78ec9c7f77e6ded13c', AddressCodec::normalizeToHex('TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t')); });
$s->run('integer helper handles 128-bit max', function ($t) { $t->same('340282366920938463463374607431768211455', DecimalInteger::fromHex('ffffffffffffffffffffffffffffffff')); });
$s->run('USDT amount helper preserves six decimals', function ($t) { $t->same('12.500000', UsdtAmount::rawToDecimal('12500000')); });
$s->run('event verification succeeds', function ($t) { $http = new QueueHttpClient(); $http->getQueue[] = response(array('data' => array(event()))); $r = verifier($http)->verify(request())->toArray(); $t->true($r['ok']); $t->same('12500000', $r['amount_raw']); });
$s->run('event verifier rejects underpayment', function ($t) { $http = new QueueHttpClient(); $http->getQueue[] = response(array('data' => array(event(array('result' => array('value' => '12499999')))))); $r = verifier($http)->verify(request())->toArray(); $t->same('amount_too_low', $r['code']); });
$s->run('event verifier rejects wrong token', function ($t) { $http = new QueueHttpClient(); $http->getQueue[] = response(array('data' => array(event(array('contract_address' => '413333333333333333333333333333333333333333'))))); $r = verifier($http)->verify(request())->toArray(); $t->same('wrong_token', $r['code']); });
$s->run('event verifier rejects wrong receiver', function ($t) { $http = new QueueHttpClient(); $http->getQueue[] = response(array('data' => array(event(array('result' => array('to' => '413333333333333333333333333333333333333333')))))); $r = verifier($http)->verify(request())->toArray(); $t->same('receiver_mismatch', $r['code']); });
$s->run('event verifier rejects old transfer', function ($t) { $http = new QueueHttpClient(); $http->getQueue[] = response(array('data' => array(event(array('block_timestamp' => strtotime('2026-09-19 23:40:00 UTC') * 1000))))); $r = verifier($http)->verify(request('12500000', '2026-09-20 00:00:00'))->toArray(); $t->same('old_transaction', $r['code']); });
$s->run('provider transport failure is classified', function ($t) { $http = new QueueHttpClient(); $http->getQueue[] = new HttpClientException('simulated timeout'); $r = verifier($http)->verify(request())->toArray(); $t->same('tron_api_error', $r['code']); });
$s->run('empty event list falls back to transaction info', function ($t) { $http = new QueueHttpClient(); $http->getQueue[] = response(array('data' => array())); $http->postQueue[] = response(array('id' => str_repeat('a', 64), 'blockNumber' => 777, 'blockTimeStamp' => strtotime('2026-09-20 00:10:00 UTC') * 1000, 'receipt' => array('result' => 'SUCCESS'), 'log' => array(txlog()))); $r = verifier($http)->verify(request('12500000', '2026-09-20 00:00:00'))->toArray(); $t->true($r['ok']); $t->same(true, $r['checked']); });
$s->run('fallback rejects failed transaction', function ($t) { $http = new QueueHttpClient(); $http->getQueue[] = response(array('data' => array())); $http->postQueue[] = response(array('id' => str_repeat('a', 64), 'receipt' => array('result' => 'REVERT'), 'log' => array())); $r = verifier($http)->verify(request())->toArray(); $t->same('transaction_failed', $r['code']); });
$s->run('verification policy classifies success as confirmed', function ($t) { $t->same(VerificationDisposition::CONFIRMED, VerificationPolicy::classify(VerificationResult::fromArray(array('ok' => true)))); });
$s->run('verification policy classifies provider outage as retryable', function ($t) { $t->same(VerificationDisposition::RETRYABLE, VerificationPolicy::classify(VerificationResult::fromArray(array('ok' => false, 'code' => 'tron_api_error')))); });
$s->run('verification policy classifies wrong receiver as rejected', function ($t) { $t->same(VerificationDisposition::REJECTED, VerificationPolicy::classify(VerificationResult::fromArray(array('ok' => false, 'code' => 'receiver_mismatch')))); });
$s->run('verification policy sends configuration anomaly to manual review', function ($t) { $t->same(VerificationDisposition::MANUAL_REVIEW, VerificationPolicy::classify(VerificationResult::fromArray(array('ok' => false, 'code' => 'config_receiver_invalid')))); });

exit($s->finish());
