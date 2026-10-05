<?php
require_once dirname(__DIR__) . '/regression/bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/autoload.php';

use CryptoPaymentCore\Chain\VerificationRequest;
use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Http\HttpClientException;
use CryptoPaymentCore\Http\HttpResponse;
use CryptoPaymentCore\Tron\TronGridUsdtVerifier;
use CryptoPaymentCore\Tron\TronNetworkConfig;

final class ConformanceHttpClient implements HttpClient {
    public array $getQueue = array();
    public array $postQueue = array();
    public function get(string $url, array $headers = array(), int $timeoutSeconds = 20): HttpResponse {
        if (!$this->getQueue) throw new HttpClientException('No GET response queued');
        $next = array_shift($this->getQueue);
        if ($next instanceof Throwable) throw $next;
        return $next;
    }
    public function postJson(string $url, array $payload, array $headers = array(), int $timeoutSeconds = 20): HttpResponse {
        if (!$this->postQueue) throw new HttpClientException('No POST response queued');
        $next = array_shift($this->postQueue);
        if ($next instanceof Throwable) throw $next;
        return $next;
    }
}

final class ConformanceSuite {
    private int $passed = 0;
    private int $failed = 0;

    public function run(string $name, callable $fn): void {
        sf_test_reset_environment();
        try {
            $fn($this);
            $this->passed++;
            echo "PASS  {$name}\n";
        } catch (Throwable $e) {
            $this->failed++;
            echo "FAIL  {$name}\n      {$e->getMessage()}\n";
        }
    }

    public function same($expected, $actual, string $message = ''): void {
        if ($expected !== $actual) {
            throw new RuntimeException(($message ? $message . ' — ' : '') . 'facade=' . var_export($expected, true) . ' core=' . var_export($actual, true));
        }
    }

    public function finish(): int {
        echo "\n{$this->passed} passed, {$this->failed} failed\n";
        return $this->failed ? 1 : 0;
    }
}

function conf_event(array $overrides = array()): array {
    $base = array(
        'event_name' => 'Transfer',
        'contract_address' => '41a614f803b6fd780986a42c78ec9c7f77e6ded13c',
        'result' => array(
            'from' => '411111111111111111111111111111111111111111',
            'to' => '412222222222222222222222222222222222222222',
            'value' => '12500000',
        ),
        'block_number' => 76543210,
        'block_timestamp' => 1789920000000,
    );
    foreach ($overrides as $key => $value) {
        $base[$key] = ($key === 'result' && is_array($value)) ? array_merge($base[$key], $value) : $value;
    }
    return $base;
}

function conf_log(string $to = '2222222222222222222222222222222222222222', string $contract = 'a614f803b6fd780986a42c78ec9c7f77e6ded13c', string $amountHex = 'bebc20'): array {
    return array(
        'address' => $contract,
        'topics' => array(
            'ddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef',
            str_repeat('0', 24) . '1111111111111111111111111111111111111111',
            str_repeat('0', 24) . $to,
        ),
        'data' => str_pad($amountHex, 64, '0', STR_PAD_LEFT),
    );
}

function conf_core(ConformanceHttpClient $http): TronGridUsdtVerifier {
    return new TronGridUsdtVerifier(
        $http,
        new TronNetworkConfig('https://api.trongrid.io', 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t')
    );
}

function conf_http_response(array $payload, int $status = 200): HttpResponse {
    return new HttpResponse($status, json_encode($payload, JSON_UNESCAPED_SLASHES));
}

function conf_compare(ConformanceSuite $t, array $facade, array $core): void {
    $keys = array('checked', 'ok', 'code', 'message', 'from_address', 'to_address', 'amount_raw', 'block_number', 'block_timestamp');
    foreach ($keys as $key) {
        $facadeValue = array_key_exists($key, $facade) ? $facade[$key] : '__ABSENT__';
        $coreValue = array_key_exists($key, $core) ? $core[$key] : '__ABSENT__';
        $t->same($facadeValue, $coreValue, $key);
    }
    if (array_key_exists('raw_response', $facade) || array_key_exists('raw_response', $core)) {
        $t->same($facade['raw_response'] ?? '__ABSENT__', $core['raw_response'] ?? '__ABSENT__', 'raw_response');
    }
}

function conf_run_event_case(ConformanceSuite $t, array $events, string $expected = '12500000', string $created = ''): void {
    $payload = array('data' => $events);
    $GLOBALS['sf_test_remote_get_queue'][] = sf_test_http_json($payload);
    $facade = sf_crypto_pay_verify_tron_usdt_payment(str_repeat('a', 64), '412222222222222222222222222222222222222222', $expected, $created);

    $http = new ConformanceHttpClient();
    $http->getQueue[] = conf_http_response($payload);
    $core = conf_core($http)->verify(new VerificationRequest(str_repeat('a', 64), '412222222222222222222222222222222222222222', $expected, $created ?: null))->toArray();

    conf_compare($t, $facade, $core);
}

function conf_run_fallback_case(ConformanceSuite $t, array $txInfo, string $expected = '12500000', string $created = ''): void {
    $GLOBALS['sf_test_remote_get_queue'][] = sf_test_http_json(array('data' => array()));
    $GLOBALS['sf_test_remote_post_queue'][] = sf_test_http_json($txInfo);
    $facade = sf_crypto_pay_verify_tron_usdt_payment(str_repeat('b', 64), '412222222222222222222222222222222222222222', $expected, $created);

    $http = new ConformanceHttpClient();
    $http->getQueue[] = conf_http_response(array('data' => array()));
    $http->postQueue[] = conf_http_response($txInfo);
    $core = conf_core($http)->verify(new VerificationRequest(str_repeat('b', 64), '412222222222222222222222222222222222222222', $expected, $created ?: null))->toArray();

    conf_compare($t, $facade, $core);
}

$s = new ConformanceSuite();
$s->run('woo facade/core: confirmed transfer success', function ($t) { conf_run_event_case($t, array(conf_event())); });
$s->run('woo facade/core: overpayment success', function ($t) { conf_run_event_case($t, array(conf_event(array('result' => array('value' => '13000000'))))); });
$s->run('woo facade/core: underpayment', function ($t) { conf_run_event_case($t, array(conf_event(array('result' => array('value' => '12499999'))))); });
$s->run('woo facade/core: wrong token', function ($t) { conf_run_event_case($t, array(conf_event(array('contract_address' => '413333333333333333333333333333333333333333')))); });
$s->run('woo facade/core: receiver mismatch', function ($t) { conf_run_event_case($t, array(conf_event(array('result' => array('to' => '413333333333333333333333333333333333333333'))))); });
$s->run('woo facade/core: no transfer event', function ($t) { conf_run_event_case($t, array(conf_event(array('event_name' => 'Approval')))); });
$s->run('woo facade/core: old transaction', function ($t) { conf_run_event_case($t, array(conf_event(array('block_timestamp' => strtotime('2026-09-19 23:40:00 UTC') * 1000))), '12500000', '2026-09-20 00:00:00'); });
$s->run('woo facade/core: fallback success', function ($t) {
    conf_run_fallback_case($t, array(
        'id' => str_repeat('b', 64),
        'blockNumber' => 777,
        'blockTimeStamp' => strtotime('2026-09-20 00:10:00 UTC') * 1000,
        'receipt' => array('result' => 'SUCCESS'),
        'log' => array(conf_log()),
    ), '12500000', '2026-09-20 00:00:00');
});
$s->run('woo facade/core: fallback failed transaction', function ($t) {
    conf_run_fallback_case($t, array('id' => str_repeat('c', 64), 'receipt' => array('result' => 'REVERT'), 'log' => array()));
});
$s->run('woo facade/core: fallback no token logs', function ($t) {
    conf_run_fallback_case($t, array('id' => str_repeat('d', 64), 'receipt' => array('result' => 'SUCCESS'), 'log' => array()));
});
$s->run('woo facade/core: provider GET failure', function ($t) {
    $GLOBALS['sf_test_remote_get_queue'][] = new WP_Error('timeout', 'simulated timeout');
    $facade = sf_crypto_pay_verify_tron_usdt_payment(str_repeat('e', 64), '412222222222222222222222222222222222222222', '12500000');
    $http = new ConformanceHttpClient();
    $http->getQueue[] = new HttpClientException('simulated timeout');
    $core = conf_core($http)->verify(new VerificationRequest(str_repeat('e', 64), '412222222222222222222222222222222222222222', '12500000'))->toArray();
    conf_compare($t, $facade, $core);
});
$s->run('woo facade/core: provider invalid response', function ($t) {
    $GLOBALS['sf_test_remote_get_queue'][] = sf_test_http_json(array('error' => 'limit'), 429);
    $facade = sf_crypto_pay_verify_tron_usdt_payment(str_repeat('f', 64), '412222222222222222222222222222222222222222', '12500000');
    $http = new ConformanceHttpClient();
    $http->getQueue[] = conf_http_response(array('error' => 'limit'), 429);
    $core = conf_core($http)->verify(new VerificationRequest(str_repeat('f', 64), '412222222222222222222222222222222222222222', '12500000'))->toArray();
    conf_compare($t, $facade, $core);
});

exit($s->finish());
