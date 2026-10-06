<?php
require_once dirname(__DIR__, 2) . '/core/autoload.php';

use CryptoPaymentCore\Contracts\RateProvider;
use CryptoPaymentCore\Quote\QuoteEngine;
use CryptoPaymentCore\Quote\QuoteUnavailable;
use CryptoPaymentCore\Quote\RateObservation;
use CryptoPaymentCore\Support\DecimalMath;

final class FixedQuoteProvider implements RateProvider {
    public function __construct(
        private readonly string $providerId,
        private readonly string|Throwable $value
    ) {}
    public function id(): string { return $this->providerId; }
    public function fetch(string $chainCode,string $assetCode,string $fiatCurrency,DateTimeImmutable $now):RateObservation {
        if($this->value instanceof Throwable) throw $this->value;
        return new RateObservation($this->providerId,$this->value,$now);
    }
}
final class QuoteSuite {
    private int $p=0,$f=0;
    public function run(string $n,callable $fn):void{try{$fn($this);$this->p++;echo "PASS  $n\n";}catch(Throwable $e){$this->f++;echo "FAIL  $n\n      {$e->getMessage()}\n";}}
    public function same(mixed $e,mixed $a,string $m=''):void{if($e!==$a)throw new RuntimeException(($m?$m.' — ':'').'expected '.var_export($e,true).', got '.var_export($a,true));}
    public function true(mixed $v,string $m=''):void{$this->same(true,$v,$m);}
    public function finish():int{echo "\n{$this->p} passed, {$this->f} failed\n";return $this->f?1:0;}
}
$now=new DateTimeImmutable('2026-10-06T05:00:00+00:00');
$s=new QuoteSuite();

$s->run('decimal quote math never uses binary floating point and rounds required raw amount upward',function($t){
    $t->same('40000000000000000',DecimalMath::quoteAssetRaw('100.00','2500',18));
    $t->same('34',DecimalMath::quoteAssetRaw('1','3',2));
    $t->same('1',DecimalMath::quoteAssetRaw('0.01','100000000',8));
});
$s->run('basis-point spread is applied with merchant-safe ceiling',function($t){
    $t->same('10050',DecimalMath::applyBasisPointsCeil('10000',50));
    $t->same('2',DecimalMath::applyBasisPointsCeil('1',1));
});
$s->run('quote engine uses median and rejects a large provider outlier',function($t)use($now){
    $engine=new QuoteEngine([
      new FixedQuoteProvider('a','2500'),
      new FixedQuoteProvider('b','2501'),
      new FixedQuoteProvider('bad','9000'),
    ],2,300);
    $q=$engine->create('quote_1','ETHEREUM','ETH',18,'fingerprint','USD','100.00',$now,120,0);
    $t->same('2500.5',$q->fiatPerAssetRate());
    $t->same(2,count($q->sources()));
    $t->same(1,count($q->rejectedSources()));
    $t->same('bad',$q->rejectedSources()[0]['provider']);
    $t->same('outlier',$q->rejectedSources()[0]['reason']);
});
$s->run('quote quorum survives one provider outage when enough independent sources remain',function($t)use($now){
    $engine=new QuoteEngine([
      new FixedQuoteProvider('a','100'),
      new FixedQuoteProvider('down',new RuntimeException('timeout')),
      new FixedQuoteProvider('b','101'),
    ],2,500);
    $q=$engine->create('quote_2','SOLANA','SOL',9,null,'USD','50',$now,60);
    $t->same('100.5',$q->fiatPerAssetRate());
    $t->same(2,count($q->sources()));
    $t->same('provider_error',$q->rejectedSources()[0]['reason']);
});
$s->run('quote engine fails closed when provider quorum is unavailable',function($t)use($now){
    $engine=new QuoteEngine([
      new FixedQuoteProvider('a','100'),
      new FixedQuoteProvider('down',new RuntimeException('timeout')),
    ],2,500);
    $thrown=false;
    try{$engine->create('quote_3','SOLANA','SOL',9,null,'USD','50',$now,60);}
    catch(QuoteUnavailable $e){$thrown=true;$t->same(1,$e->diagnostics['successful_sources']);}
    $t->true($thrown);
});
$s->run('quote locks TTL spread and exact asset amount snapshot',function($t)use($now){
    $engine=new QuoteEngine([
      new FixedQuoteProvider('a','2500'),
      new FixedQuoteProvider('b','2500'),
    ],2,100);
    $q=$engine->create('quote_4','ETHEREUM','ETH',18,'fp','USD','100',$now,90,50);
    $t->same('40000000000000000',$q->baseAmountRaw());
    $t->same('40200000000000000',$q->expectedAmountRaw());
    $t->same('0.040200000000000000',$q->expectedAmount()->decimal());
    $t->same('2026-10-06T05:01:30+00:00',$q->expiresAt()->format(DATE_ATOM));
    $t->same(false,$q->isExpired(new DateTimeImmutable('2026-10-06T05:01:30+00:00')));
    $t->same(true,$q->isExpired(new DateTimeImmutable('2026-10-06T05:01:31+00:00')));
});

exit($s->finish());
