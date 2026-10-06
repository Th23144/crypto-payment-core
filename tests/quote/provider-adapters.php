<?php
require_once dirname(__DIR__,2).'/runtime/autoload.php';

use DateTimeImmutable;
use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Http\HttpResponse;
use CryptoPaymentCore\Quote\QuoteEngine;
use CryptoPaymentCore\Quote\QuoteUnavailable;
use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Rate\BitstampRateProvider;
use CryptoPaymentRuntime\Rate\CoinbaseExchangeRateProvider;
use CryptoPaymentRuntime\Rate\ConfiguredRateProviderFactory;

final class RateFixtureHttp implements HttpClient {
    public array $queue=[];
    public array $urls=[];
    public function get(string $url,array $headers=[],int $timeoutSeconds=20):HttpResponse{
        $this->urls[]=['url'=>$url,'headers'=>$headers,'timeout'=>$timeoutSeconds];
        if(!$this->queue)throw new RuntimeException('No fixture response queued.');
        return array_shift($this->queue);
    }
    public function postJson(string $url,array $payload,array $headers=[],int $timeoutSeconds=20):HttpResponse{
        throw new RuntimeException('POST not expected.');
    }
}
final class ProviderSuite {
    private int $p=0,$f=0;
    public function run(string $n,callable $fn):void{try{$fn($this);$this->p++;echo "PASS  $n\n";}catch(Throwable $e){$this->f++;echo "FAIL  $n\n      {$e->getMessage()}\n";}}
    public function same(mixed $e,mixed $a,string $m=''):void{if($e!==$a)throw new RuntimeException(($m?$m.' — ':'').'expected '.var_export($e,true).', got '.var_export($a,true));}
    public function true(bool $v,string $m=''):void{$this->same(true,$v,$m);}
    public function finish():int{echo "\n{$this->p} passed, {$this->f} failed\n";return $this->f?1:0;}
}
function rateConfig(array $providers,int $minimum=2):RuntimeConfig{
    return new RuntimeConfig(
        '/tmp/rate.sqlite','/tmp/rate-locks','0123456789abcdef0123456789abcdef',false,
        'https://api.trongrid.io','','TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t','','',10,
        [],[],[],$providers,$minimum,300,120,0,900
    );
}

$now=new DateTimeImmutable('2026-10-06T05:00:00+00:00');
$s=new ProviderSuite();

$s->run('Coinbase Exchange adapter preserves exact string price and provider timestamp',function($t)use($now){
    $http=new RateFixtureHttp();
    $http->queue[]=new HttpResponse(200,'{"trade_id":1,"price":"2500.125","time":"2026-10-06T04:59:45.000Z"}');
    $provider=new CoinbaseExchangeRateProvider($http,'coinbase',[],120,30,7);
    $o=$provider->fetch('ETHEREUM','ETH','USD',$now);
    $t->same('2500.125',$o->fiatPerAsset);
    $t->same('2026-10-06T04:59:45+00:00',$o->observedAt->format(DATE_ATOM));
    $t->same('https://api.exchange.coinbase.com/products/ETH-USD/ticker',$http->urls[0]['url']);
    $t->same(7,$http->urls[0]['timeout']);
});

$s->run('Coinbase Exchange adapter supports explicit chain-aware pair mapping',function($t)use($now){
    $http=new RateFixtureHttp();
    $http->queue[]=new HttpResponse(200,'{"price":"1.0001","time":"2026-10-06T04:59:59Z"}');
    $provider=new CoinbaseExchangeRateProvider($http,'coinbase',['TRON:USDT/USD'=>'USDT-USD']);
    $provider->fetch('TRON','USDT','USD',$now);
    $t->same('https://api.exchange.coinbase.com/products/USDT-USD/ticker',$http->urls[0]['url']);
});

$s->run('Coinbase Exchange stale observation is rejected before quote aggregation',function($t)use($now){
    $http=new RateFixtureHttp();
    $http->queue[]=new HttpResponse(200,'{"price":"2500","time":"2026-10-06T04:57:59Z"}');
    $provider=new CoinbaseExchangeRateProvider($http,'coinbase',[],120,30);
    $thrown=false;
    try{$provider->fetch('ETHEREUM','ETH','USD',$now);}catch(\CryptoPaymentCore\Quote\RateProviderFailure $e){$thrown=true;$t->same('stale_observation',$e->reason);}
    $t->true($thrown);
});

$s->run('Coinbase Exchange future timestamp beyond skew is rejected',function($t)use($now){
    $http=new RateFixtureHttp();
    $http->queue[]=new HttpResponse(200,'{"price":"2500","time":"2026-10-06T05:00:31Z"}');
    $provider=new CoinbaseExchangeRateProvider($http,'coinbase',[],120,30);
    $thrown=false;
    try{$provider->fetch('ETHEREUM','ETH','USD',$now);}catch(\CryptoPaymentCore\Quote\RateProviderFailure $e){$thrown=true;$t->same('future_observation',$e->reason);}
    $t->true($thrown);
});

$s->run('Bitstamp adapter preserves exact last price and Unix provider timestamp',function($t)use($now){
    $http=new RateFixtureHttp();
    $timestamp=(string)(new DateTimeImmutable('2026-10-06T04:59:50+00:00'))->getTimestamp();
    $http->queue[]=new HttpResponse(200,json_encode(['last'=>'62450.125','timestamp'=>$timestamp],JSON_THROW_ON_ERROR));
    $provider=new BitstampRateProvider($http,'bitstamp',[],120,30,6);
    $o=$provider->fetch('BITCOIN','BTC','USD',$now);
    $t->same('62450.125',$o->fiatPerAsset);
    $t->same('2026-10-06T04:59:50+00:00',$o->observedAt->format(DATE_ATOM));
    $t->same('https://www.bitstamp.net/api/v2/ticker/btcusd/',$http->urls[0]['url']);
    $t->same(6,$http->urls[0]['timeout']);
});

$s->run('Bitstamp adapter supports explicit pair mapping',function($t)use($now){
    $http=new RateFixtureHttp();
    $timestamp=(string)(new DateTimeImmutable('2026-10-06T04:59:55+00:00'))->getTimestamp();
    $http->queue[]=new HttpResponse(200,json_encode(['last'=>'2501','timestamp'=>$timestamp],JSON_THROW_ON_ERROR));
    $provider=new BitstampRateProvider($http,'bitstamp',['ETH/USD'=>'ethusd']);
    $provider->fetch('ETHEREUM','ETH','USD',$now);
    $t->same('https://www.bitstamp.net/api/v2/ticker/ethusd/',$http->urls[0]['url']);
});

$s->run('Bitstamp stale observation is rejected',function($t)use($now){
    $http=new RateFixtureHttp();
    $timestamp=(string)(new DateTimeImmutable('2026-10-06T04:57:59+00:00'))->getTimestamp();
    $http->queue[]=new HttpResponse(200,json_encode(['last'=>'62450','timestamp'=>$timestamp],JSON_THROW_ON_ERROR));
    $provider=new BitstampRateProvider($http,'bitstamp',[],120,30);
    $thrown=false;
    try{$provider->fetch('BITCOIN','BTC','USD',$now);}catch(\CryptoPaymentCore\Quote\RateProviderFailure $e){$thrown=true;$t->same('stale_observation',$e->reason);}
    $t->true($thrown);
});

$s->run('quote diagnostics preserve stale-observation rejection reason and fail closed on lost quorum',function($t)use($now){
    $a=new RateFixtureHttp();$b=new RateFixtureHttp();
    $a->queue[]=new HttpResponse(200,'{"price":"2500","time":"2026-10-06T04:59:50Z"}');
    $b->queue[]=new HttpResponse(200,'{"last":"2501","timestamp":"'.(new DateTimeImmutable('2026-10-06T04:55:00+00:00'))->getTimestamp().'"}');
    $engine=new QuoteEngine([
        new CoinbaseExchangeRateProvider($a,'coinbase',[],120,30),
        new BitstampRateProvider($b,'bitstamp',[],120,30),
    ],2,300);
    $thrown=false;
    try{$engine->create('q','ETHEREUM','ETH',18,null,'USD','100',$now,120,0);}
    catch(QuoteUnavailable $e){
        $thrown=true;
        $t->same(1,$e->diagnostics['successful_sources']);
        $t->same('stale_observation',$e->diagnostics['rejected_sources'][0]['reason']);
    }
    $t->true($thrown);
});

$s->run('configured factory builds Coinbase and Bitstamp providers into a reliable quorum',function($t)use($now){
    $http=new RateFixtureHttp();
    $http->queue[]=new HttpResponse(200,'{"price":"2500","time":"2026-10-06T04:59:50Z"}');
    $http->queue[]=new HttpResponse(200,'{"last":"2501","timestamp":"'.(new DateTimeImmutable('2026-10-06T04:59:55+00:00'))->getTimestamp().'"}');
    $engine=ConfiguredRateProviderFactory::engine(rateConfig([
        ['id'=>'coinbase','type'=>'coinbase_exchange','max_age_seconds'=>120],
        ['id'=>'bitstamp','type'=>'bitstamp','max_age_seconds'=>120],
    ]),$http);
    if($engine===null)throw new RuntimeException('factory returned null');
    $q=$engine->create('q2','ETHEREUM','ETH',18,null,'USD','100',$now,120,0);
    $t->same('2500.5',$q->fiatPerAssetRate());
    $t->same(2,count($q->sources()));
    $t->same('2026-10-06T04:59:50+00:00',$q->sources()[0]['observed_at']);
    $t->same('2026-10-06T04:59:55+00:00',$q->sources()[1]['observed_at']);
});

$s->run('first-party adapters reject malformed exact-price response instead of accepting JSON floats',function($t)use($now){
    $http=new RateFixtureHttp();
    $http->queue[]=new HttpResponse(200,'{"price":2500.125,"time":"2026-10-06T04:59:50Z"}');
    $provider=new CoinbaseExchangeRateProvider($http,'coinbase');
    $thrown=false;
    try{$provider->fetch('ETHEREUM','ETH','USD',$now);}catch(\CryptoPaymentCore\Quote\RateProviderFailure $e){$thrown=true;$t->same('invalid_response',$e->reason);}
    $t->true($thrown);
});

exit($s->finish());
