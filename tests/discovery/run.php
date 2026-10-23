<?php
require_once dirname(__DIR__, 2) . '/core/autoload.php';

use CryptoPaymentCore\Chain\IncomingTransferScan;
use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Http\HttpClientException;
use CryptoPaymentCore\Http\HttpResponse;
use CryptoPaymentCore\Tron\AddressCodec;
use CryptoPaymentCore\Tron\TronGridIncomingTransferDiscovery;
use CryptoPaymentCore\Tron\TronNetworkConfig;

final class DiscoveryFakeHttp implements HttpClient {
    public array $requests = array();
    public array $queue = array();
    public function get(string $url, array $headers = array(), int $timeoutSeconds = 20): HttpResponse {
        $this->requests[] = compact('url', 'headers', 'timeoutSeconds');
        if (!$this->queue) throw new HttpClientException('Fixture exhausted');
        $next = array_shift($this->queue);
        if ($next instanceof \Throwable) throw $next;
        return $next;
    }
    public function postJson(string $url, array $payload, array $headers = array(), int $timeoutSeconds = 20): HttpResponse {
        throw new \RuntimeException('Watch-only discovery must never POST or broadcast.');
    }
}
final class DiscoverySuite {
    private int $pass = 0;
    private int $fail = 0;
    public function run(string $name, callable $test): void {
        try { $test($this); $this->pass++; echo "PASS  $name\n"; }
        catch (\Throwable $e) { $this->fail++; echo "FAIL  $name: {$e->getMessage()}\n"; }
    }
    public function eq($expected, $actual): void {
        if ($expected !== $actual) throw new \RuntimeException('expected '.var_export($expected,true).', got '.var_export($actual,true));
    }
    public function yes(bool $condition): void { $this->eq(true,$condition); }
    public function fails(callable $fn): void {
        try { $fn(); } catch (\Throwable $e) { return; }
        throw new \RuntimeException('Expected fail-closed exception');
    }
    public function end(): int { echo "{$this->pass} passed, {$this->fail} failed\n"; return $this->fail ? 1 : 0; }
}
function scanFixture(string $chain, string $receiver = '412222222222222222222222222222222222222222', ?string $cursor = null, int $limit = 20): IncomingTransferScan {
    $time = strtotime('2026-09-20 00:00:00 UTC') * 1000;
    return new IncomingTransferScan($chain, 'USDT', $receiver, $time, $time + 600000, $limit, $cursor);
}
function transferFixture(string $contract, array $overrides = array()): array {
    $base = array(
        'transaction_id' => str_repeat('a', 64),
        'token_info' => array('address' => $contract, 'decimals' => 6, 'symbol' => 'USDT'),
        'block_timestamp' => strtotime('2026-09-20 00:02:00 UTC') * 1000,
        'from' => '411111111111111111111111111111111111111111',
        'to' => '412222222222222222222222222222222222222222',
        'type' => 'Transfer',
        'value' => '12500000',
    );
    return array_replace($base, $overrides);
}
function discoverFixture(string $chain, string $contract, DiscoveryFakeHttp $http, string $url): TronGridIncomingTransferDiscovery {
    return new TronGridIncomingTransferDiscovery($http, new TronNetworkConfig($url, $contract), $chain);
}
function pageFixture(array $rows, ?string $fingerprint = null): HttpResponse {
    $p = array('success' => true, 'data' => $rows, 'meta' => array());
    if ($fingerprint !== null) $p['meta']['fingerprint'] = $fingerprint;
    return new HttpResponse(200, json_encode($p, JSON_THROW_ON_ERROR));
}

$s = new DiscoverySuite();
$cases = array(
    'TRON' => array('https://api.trongrid.io', '41a614f803b6fd780986a42c78ec9c7f77e6ded13c'),
    'TRON_NILE' => array('https://nile.trongrid.io', 'TXYZopYRdj2D9XRtbG411XZZ3kM5VkAeBf'),
    'TRON_SHASTA' => array('https://api.shasta.trongrid.io', 'TG3XXyExBkPp9nzdajDZsozEu4BkaSJozs'),
);
foreach ($cases as $chain => [$api, $contract]) {
    $s->run("$chain discovers a confirmed incoming token transfer without assigning a payment", function ($t) use ($chain, $api, $contract) {
        $http = new DiscoveryFakeHttp();
        $http->queue[] = pageFixture(array(transferFixture($contract)));
        $page = discoverFixture($chain, $contract, $http, $api)->scan(scanFixture($chain));
        $t->eq(1, count($page->candidates));
        $candidate = $page->candidates[0];
        $t->eq($chain, $candidate->chainCode);
        $t->eq('12500000', $candidate->amountRaw);
        $t->eq(str_repeat('a',64), $candidate->transactionHash);
        $t->eq(null, $page->nextCursor);
        $t->eq(1, count($http->requests));
        $parts = parse_url($http->requests[0]['url']);
        $params = array(); parse_str($parts['query'], $params);
        $t->eq('true', $params['only_confirmed']);
        $t->eq('true', $params['only_to']);
        $t->eq('block_timestamp,asc', $params['order_by']);
        $t->eq(AddressCodec::normalizeToHex($contract), AddressCodec::normalizeToHex($params['contract_address']));
        $t->eq((string) scanFixture($chain)->sinceMilliseconds, $params['min_timestamp']);
        $t->eq((string) scanFixture($chain)->untilMilliseconds, $params['max_timestamp']);
        $t->eq('/v1/accounts/' . AddressCodec::hexToBase58Check('412222222222222222222222222222222222222222') . '/transactions/trc20', $parts['path']);
        $t->eq(parse_url($api, PHP_URL_HOST), $parts['host']);
    });
}
$s->run('wrong asset query cannot issue provider request', function ($t) {
    $http = new DiscoveryFakeHttp();
    $scanner = discoverFixture('TRON', $cases = '41a614f803b6fd780986a42c78ec9c7f77e6ded13c', $http, 'https://api.trongrid.io');
    $base = scanFixture('TRON');
    $t->fails(fn() => $scanner->scan(new IncomingTransferScan('TRON', 'TRX', $base->receiverAddress, $base->sinceMilliseconds, $base->untilMilliseconds)));
    $t->fails(fn() => $scanner->scan(scanFixture('TRON_NILE')));
    $t->eq(0, count($http->requests));
});
$s->run('wrong contract and wrong receiver are filtered despite provider filters', function ($t) {
    $http = new DiscoveryFakeHttp();
    $correct = '41a614f803b6fd780986a42c78ec9c7f77e6ded13c';
    $http->queue[] = pageFixture(array(
        transferFixture('413333333333333333333333333333333333333333'),
        transferFixture($correct, array('to'=>'413333333333333333333333333333333333333333')),
        transferFixture($correct, array('type'=>'Approval')),
    ));
    $page = discoverFixture('TRON', $correct, $http, 'https://api.trongrid.io')->scan(scanFixture('TRON'));
    $t->eq(0, count($page->candidates));
});
$s->run('pagination uses original filters and encoded cursor without changing scan range', function ($t) {
    $http = new DiscoveryFakeHttp();
    $contract = '41a614f803b6fd780986a42c78ec9c7f77e6ded13c';
    $http->queue[] = pageFixture(array(transferFixture($contract)), 'next+1/=');
    $http->queue[] = pageFixture(array());
    $scanner = discoverFixture('TRON', $contract, $http, 'https://api.trongrid.io');
    $one = $scanner->scan(scanFixture('TRON'));
    $t->eq('next+1/=', $one->nextCursor);
    $second = $scanner->scan(scanFixture('TRON', cursor: $one->nextCursor));
    $t->eq(0, count($second->candidates));
    $params = array(); parse_str(parse_url($http->requests[1]['url'],PHP_URL_QUERY),$params);
    $t->eq('next+1/=', $params['fingerprint']);
    $t->eq((string) scanFixture('TRON')->sinceMilliseconds, $params['min_timestamp']);
});
$s->run('full page without continuation cannot silently skip more transfers', function ($t) {
    $http = new DiscoveryFakeHttp();
    $contract = '41a614f803b6fd780986a42c78ec9c7f77e6ded13c';
    $http->queue[] = pageFixture(array(transferFixture($contract)));
    $scanner = discoverFixture('TRON',$contract,$http,'https://api.trongrid.io');
    $t->fails(fn() => $scanner->scan(scanFixture('TRON',limit:1)));
});
$s->run('repeated cursor and malformed cursor fail closed', function ($t) {
    $http = new DiscoveryFakeHttp();
    $contract = '41a614f803b6fd780986a42c78ec9c7f77e6ded13c';
    $http->queue[] = pageFixture(array(), 'repeat');
    $scanner = discoverFixture('TRON',$contract,$http,'https://api.trongrid.io');
    $t->fails(fn() => $scanner->scan(scanFixture('TRON',cursor:'repeat')));
    $t->fails(fn() => scanFixture('TRON',cursor:"\n"));
});
foreach (array(
    'provider 429' => new HttpResponse(429,'{}'),
    'provider success=false' => new HttpResponse(200,'{"success":false,"data":[]}'),
    'provider missing data' => new HttpResponse(200,'{"success":true}'),
    'provider invalid JSON' => new HttpResponse(200,'{'),
    'invalid token contract metadata' => pageFixture(array(transferFixture('wrong address'))),
    'negative raw amount' => pageFixture(array(transferFixture('41a614f803b6fd780986a42c78ec9c7f77e6ded13c',array('value'=>'-1')))),
    'invalid chain hash' => pageFixture(array(transferFixture('41a614f803b6fd780986a42c78ec9c7f77e6ded13c',array('transaction_id'=>'not-a-tx')))),
    'invalid token decimals' => pageFixture(array(transferFixture('41a614f803b6fd780986a42c78ec9c7f77e6ded13c',array('token_info'=>array('address'=>'41a614f803b6fd780986a42c78ec9c7f77e6ded13c','decimals'=>18))))),
    'transfer outside bounded time' => pageFixture(array(transferFixture('41a614f803b6fd780986a42c78ec9c7f77e6ded13c',array('block_timestamp'=>strtotime('2026-09-21 UTC')*1000)))),
) as $name => $bad) {
    $s->run("$name never returns an assignable candidate", function ($t) use ($bad) {
        $http = new DiscoveryFakeHttp();
        $http->queue[] = $bad;
        $scanner = discoverFixture('TRON','41a614f803b6fd780986a42c78ec9c7f77e6ded13c',$http,'https://api.trongrid.io');
        $t->fails(fn() => $scanner->scan(scanFixture('TRON')));
    });
}
$s->run('transport error propagates as safe failure, no retry side effects', function ($t) {
    $http = new DiscoveryFakeHttp();
    $http->queue[] = new HttpClientException('secret raw provider error');
    $scanner = discoverFixture('TRON','41a614f803b6fd780986a42c78ec9c7f77e6ded13c',$http,'https://api.trongrid.io');
    $t->fails(fn() => $scanner->scan(scanFixture('TRON')));
    $t->eq(1, count($http->requests));
});
exit($s->end());
