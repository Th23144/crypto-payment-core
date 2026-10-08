<?php
require_once dirname(__DIR__) . '/autoload.php';

use CryptoPaymentCore\Application\PaymentApplicationService;
use CryptoPaymentCore\Chain\ChainVerifier;
use CryptoPaymentCore\Chain\VerificationRequest;
use CryptoPaymentCore\Chain\VerificationResult;
use CryptoPaymentCore\Contracts\Clock;
use CryptoPaymentCore\Contracts\EventPublisher;
use CryptoPaymentCore\Contracts\LockManager;
use CryptoPaymentCore\Contracts\PaymentRepository;
use CryptoPaymentCore\Contracts\TransactionRepository;
use CryptoPaymentCore\Contracts\VerifierRegistry;
use CryptoPaymentCore\Domain\Event\DomainEvent;
use CryptoPaymentCore\Domain\Exception\TransactionConflict;
use CryptoPaymentCore\Domain\Payment\Payment;
use CryptoPaymentCore\Domain\Transaction\Transaction;
use CryptoPaymentCore\Quote\Quote;
use CryptoPaymentCore\Support\Base58;
use CryptoPaymentCore\PaymentRequest\PaymentRequestBuilder;
use CryptoPaymentRuntime\Api\Application;
use CryptoPaymentRuntime\Asset\ConfiguredAssetRegistry;
use CryptoPaymentRuntime\Asset\EvmPresetCatalog;
use CryptoPaymentRuntime\Api\Request;
use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Repository\IdempotencyStore;
use CryptoPaymentRuntime\ReceivingAddress\ReceivingAddressStore;
use CryptoPaymentRuntime\ReceivingAddress\ReceivingAddressReplenisher;
use CryptoPaymentRuntime\ReceivingAddress\ReceivingAddressDerivationException;
use CryptoPaymentRuntime\Quote\QuoteStore;
use CryptoPaymentRuntime\Rate\ConfiguredRateProviderFactory;
use CryptoPaymentRuntime\Rate\HttpJsonRateProvider;
use CryptoPaymentRuntime\Webhook\WebhookDispatcher;
use CryptoPaymentRuntime\Checkout\CheckoutSession;
use CryptoPaymentRuntime\Checkout\CheckoutSessionStore;

final class MemPayments implements PaymentRepository {
    public array $rows=[];
    public function findById(string $id): ?Payment { return $this->rows[$id]??null; }
    public function findByExternalReference(string $ref): ?Payment { foreach($this->rows as $p) if($p->externalReference()===$ref)return $p; return null; }
    public function save(Payment $p): void { $this->rows[$p->id()]=$p; }
}
final class MemTx implements TransactionRepository {
    public array $rows=[];
    public function findByChainAndHash(string $c,string $h): ?Transaction { return $this->rows[strtoupper($c).':'.$h]??null; }
    public function claim(Transaction $t): void { $k=strtoupper($t->chainCode()).':'.$t->hash(); if(isset($this->rows[$k])&&$this->rows[$k]->paymentId()!==$t->paymentId()) throw new TransactionConflict($this->rows[$k]->paymentId()); $this->rows[$k]=$t; }
}
final class MemLocks implements LockManager { public function synchronized(string $scope, callable $cb){ return $cb(); } }
final class FakeClock implements Clock {
    public DateTimeImmutable $value;
    public function __construct(){ $this->value=new DateTimeImmutable('2026-09-21T20:00:00+00:00'); }
    public function now(): DateTimeImmutable { return $this->value; }
}
final class MemEvents implements EventPublisher { public array $events=[]; public function publish(DomainEvent $e): void {$this->events[]=$e;} }
final class MemIdem implements IdempotencyStore {
    public array $rows=[];
    public function get(string $k): ?array{return $this->rows[$k]??null;}
    public function requestHashesForPayment(string $paymentId):array{
        $hashes=[];
        foreach($this->rows as $row)if($row['payment_id']===$paymentId)$hashes[$row['request_hash']]=true;
        return array_keys($hashes);
    }
    public function put(string $k,string $h,string $p,string $c):void{$this->rows[$k]=['idempotency_key'=>$k,'request_hash'=>$h,'payment_id'=>$p,'created_at'=>$c];}
}
final class MemReceivingAddresses implements ReceivingAddressStore {
    public array $rows=[];
    private int $seq=0;
    public function register(string $c,string $a,string $n,string $address,?string $label,DateTimeImmutable $now):array{
        foreach($this->rows as $row) if($row['chain']===strtoupper($c)&&$row['asset']===strtoupper($a)&&$row['network']===$n&&$row['address']===$address)return $row;
        $id='addr_'.(++$this->seq);
        return $this->rows[$id]=['id'=>$id,'chain'=>strtoupper($c),'asset'=>strtoupper($a),'network'=>$n,'address'=>$address,'label'=>$label,'status'=>'available','assigned_payment_id'=>null,'created_at'=>$now->format(DATE_ATOM),'assigned_at'=>null,'retired_at'=>null];
    }
    public function reserve(string $c,string $a,string $n,string $paymentId,DateTimeImmutable $now):?array{
        foreach($this->rows as $id=>$row) if($row['assigned_payment_id']===$paymentId)return $row;
        foreach($this->rows as $id=>$row){
            if($row['chain']===strtoupper($c)&&$row['asset']===strtoupper($a)&&$row['network']===$n&&$row['status']==='available'){
                $row['status']='assigned';$row['assigned_payment_id']=$paymentId;$row['assigned_at']=$now->format(DATE_ATOM);
                return $this->rows[$id]=$row;
            }
        }
        return null;
    }
    public function findByPaymentId(string $paymentId):?array{foreach($this->rows as $row)if($row['assigned_payment_id']===$paymentId)return $row;return null;}
    public function registerMany(string $c,string $a,string $n,array $entries,DateTimeImmutable $now):array{
        $created=0;$existing=0;$rows=[];
        foreach($entries as $entry){
            $before=count($this->rows);
            $row=$this->register($c,$a,$n,(string)$entry['address'],$entry['label']??null,$now);
            if(count($this->rows)>$before)$created++;else$existing++;
            $rows[]=$row;
        }
        return ['created'=>$created,'existing'=>$existing,'rows'=>$rows];
    }
    public function counts(string $c,string $a,?string $n=null):array{
        $out=['available'=>0,'assigned'=>0,'retired'=>0,'total'=>0];
        $c=strtoupper($c);$a=strtoupper($a);
        foreach($this->rows as $row){
            if($row['chain']!==$c||$row['asset']!==$a||($n!==null&&$row['network']!==$n))continue;
            $out['total']++;if(isset($out[$row['status']]))$out[$row['status']]++;
        }
        return $out;
    }
    public function summaries():array{
        $groups=[];
        foreach($this->rows as $row){
            $key=$row['chain'].':'.$row['asset'].':'.$row['network'];
            if(!isset($groups[$key]))$groups[$key]=['chain'=>$row['chain'],'asset'=>$row['asset'],'network'=>$row['network'],'available'=>0,'assigned'=>0,'retired'=>0,'total'=>0];
            $groups[$key]['total']++;if(isset($groups[$key][$row['status']]))$groups[$key][$row['status']]++;
        }
        return array_values($groups);
    }
    public function all(int $limit=500):array{return array_slice(array_values($this->rows),0,$limit);}
    public function retire(string $id,DateTimeImmutable $now):bool{
        if(!isset($this->rows[$id])||$this->rows[$id]['status']!=='available')return false;
        $this->rows[$id]['status']='retired';$this->rows[$id]['retired_at']=$now->format(DATE_ATOM);return true;
    }
}
final class FakeReceivingReplenisher implements ReceivingAddressReplenisher {
    public array $calls=[];
    public array $statusRows=[];
    public array $result=[];
    public ?ReceivingAddressDerivationException $error=null;
    public function replenish(string $chainCode,string $assetCode,int $count):array{
        $this->calls[]=['chain'=>$chainCode,'asset'=>$assetCode,'count'=>$count];
        if($this->error!==null)throw $this->error;
        return $this->result;
    }
    public function status():array{return $this->statusRows;}
}
final class MemQuotes implements QuoteStore {
    public array $rows=[];public array $idem=[];public array $consumed=[];
    public function save(Quote $q,string $k,string $h):void{$this->rows[$q->id()]=$q;$this->idem[$k]=['request_hash'=>$h,'quote'=>$q];}
    public function findById(string $id):?Quote{return $this->rows[$id]??null;}
    public function findByIdempotencyKey(string $k):?array{return $this->idem[$k]??null;}
    public function consumedPaymentId(string $id):?string{return $this->consumed[$id]??null;}
    public function consume(string $id,string $paymentId,DateTimeImmutable $now):string{
        $q=$this->rows[$id]??null;if(!$q)return 'not_found';
        if($q->isExpired($now))return 'expired';
        if(isset($this->consumed[$id]))return $this->consumed[$id]===$paymentId?'already_consumed_same':'already_consumed_other';
        $this->consumed[$id]=$paymentId;return 'consumed';
    }
}
final class MemCheckoutSessions implements CheckoutSessionStore {
    public array $rows=[];public array $byToken=[];public array $idem=[];
    public function save(CheckoutSession $s,string $k,string $h):void{
        $this->rows[$s->id]=$s;$this->byToken[$s->publicToken]=$s;$this->idem[$k]=['request_hash'=>$h,'session'=>$s];
    }
    public function findById(string $id):?CheckoutSession{return $this->rows[$id]??null;}
    public function findByPublicToken(string $token):?CheckoutSession{return $this->byToken[$token]??null;}
    public function findByIdempotencyKey(string $key):?array{return $this->idem[$key]??null;}
}
final class NoRateHttp implements \CryptoPaymentCore\Contracts\HttpClient {
    public function get(string $u,array $h=[],int $t=20):\CryptoPaymentCore\Http\HttpResponse{throw new RuntimeException('HTTP not expected');}
    public function postJson(string $u,array $p,array $h=[],int $t=20):\CryptoPaymentCore\Http\HttpResponse{throw new RuntimeException('HTTP not expected');}
}
final class QueueRateHttp implements \CryptoPaymentCore\Contracts\HttpClient {
    public array $queue=[];public array $urls=[];
    public function get(string $u,array $h=[],int $t=20):\CryptoPaymentCore\Http\HttpResponse{
        $this->urls[]=$u;
        if(!$this->queue)throw new RuntimeException('No rate response queued.');
        return array_shift($this->queue);
    }
    public function postJson(string $u,array $p,array $h=[],int $t=20):\CryptoPaymentCore\Http\HttpResponse{throw new RuntimeException('POST not expected');}
}
final class FakeVerifier implements ChainVerifier {
    public array $queue=[];
    public int $calls=0;
    public function verify(VerificationRequest $r): VerificationResult { $this->calls++; return array_shift($this->queue) ?? VerificationResult::fromArray(['ok'=>false,'code'=>'tron_api_error']); }
}
final class FakeRegistry implements VerifierRegistry { public function __construct(public FakeVerifier $v){} public function forAsset(string $c,string $t): ChainVerifier { return $this->v; } }

final class Suite {
    private int $p=0,$f=0;
    public function run(string $n, callable $fn):void{try{$fn($this);$this->p++;echo "PASS  $n\n";}catch(Throwable $e){$this->f++;echo "FAIL  $n\n      {$e->getMessage()}\n";}}
    public function same(mixed $e,mixed $a,string $m=''):void{if($e!==$a)throw new RuntimeException(($m?$m.' — ':'').'expected '.var_export($e,true).', got '.var_export($a,true));}
    public function true(mixed $a,string $m=''):void{$this->same(true,$a,$m);} public function finish():int{echo "\n{$this->p} passed, {$this->f} failed\n";return $this->f?1:0;}
}

function cfg(string $key='0123456789abcdef0123456789abcdef', bool $dev=false, array $evm=[], array $solana=[], array $bitcoin=[], array $rates=[], int $minSources=2, int $maxDeviation=300, int $ttl=120, int $spread=0, int $receivingLowThreshold=0, array $receivingLowThresholds=[], array $evmPresets=[]): RuntimeConfig {
    return new RuntimeConfig('/tmp/x.sqlite','/tmp/locks',$key,$dev,'https://api.trongrid.io','','TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t','','',10,$evm,$solana,$bitcoin,$rates,$minSources,$maxDeviation,$ttl,$spread,900,$receivingLowThreshold,$receivingLowThresholds,$evmPresets);
}
function fixture(?RuntimeConfig $cfg=null, ?ReceivingAddressReplenisher $replenisher=null): array {
    $cfg ??= cfg();
    $payments=new MemPayments();$tx=new MemTx();$locks=new MemLocks();$clock=new FakeClock();$events=new MemEvents();$verifier=new FakeVerifier();$idem=new MemIdem();$receiving=new MemReceivingAddresses();$quotes=new MemQuotes();$checkout=new MemCheckoutSessions();
    $assets=new ConfiguredAssetRegistry($cfg);
    $service=new PaymentApplicationService($payments,$tx,$locks,$clock,$events,new FakeRegistry($verifier),$assets);
    $quoteEngine=ConfiguredRateProviderFactory::engine($cfg,new NoRateHttp());
    $paymentRequests=new PaymentRequestBuilder();
    $app=new Application($cfg,$service,$payments,$idem,$locks,$clock,$assets,$receiving,$quoteEngine,$quotes,$paymentRequests,$checkout,$events,$replenisher);
    return compact('payments','tx','locks','clock','events','verifier','idem','service','app','assets','receiving','quotes','quoteEngine','paymentRequests','checkout','replenisher');
}
function req(string $method,string $path,array $body=[],array $headers=[]):Request{return new Request($method,$path,$headers,$body===[]?'':json_encode($body,JSON_THROW_ON_ERROR));}
function auth():array{return ['Authorization'=>'Bearer 0123456789abcdef0123456789abcdef'];}
function createBody(string $ref='order_1'):array{return ['external_reference'=>$ref,'chain'=>'TRON','token'=>'USDT','token_decimals'=>6,'expected_amount_raw'=>'12500000','receiver_address'=>'412222222222222222222222222222222222222222','fiat_currency'=>'USD','fiat_amount'=>'12.50'];}
function verified():VerificationResult{return VerificationResult::fromArray(['ok'=>true,'amount_raw'=>'12500000','from_address'=>'411111111111111111111111111111111111111111','to_address'=>'412222222222222222222222222222222222222222','block_number'=>123,'block_timestamp'=>'2026-09-21 20:01:00','raw_response'=>['fixture'=>true]]);}
function evmConfig():array{return [
  [
    'chain'=>'ETHEREUM','network'=>'mainnet','asset'=>'USDT','decimals'=>6,'kind'=>'token',
    'contract'=>'0xaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
    'rpc_url'=>'https://rpc.example','chain_id'=>1,'confirmations'=>12,
  ],
  [
    'chain'=>'ETHEREUM','network'=>'mainnet','asset'=>'ETH','decimals'=>18,'kind'=>'native',
    'rpc_url'=>'https://rpc.example','chain_id'=>1,'confirmations'=>12,
  ],
];}
function evmBody(string $ref='evm_order_1'):array{return ['external_reference'=>$ref,'chain'=>'ETHEREUM','asset'=>'USDT','expected_amount_raw'=>'12500000','receiver_address'=>'0x2222222222222222222222222222222222222222','fiat_currency'=>'USD','fiat_amount'=>'12.50'];}
function nativeBody(string $ref='eth_order_1'):array{return ['external_reference'=>$ref,'chain'=>'ETHEREUM','asset'=>'ETH','expected_amount_raw'=>'1000000000000000000','receiver_address'=>'0x2222222222222222222222222222222222222222','fiat_currency'=>'USD','fiat_amount'=>'2500.00'];}
function verifiedEvm():VerificationResult{return VerificationResult::fromArray(['ok'=>true,'amount_raw'=>'12500000','from_address'=>'0x1111111111111111111111111111111111111111','to_address'=>'0x2222222222222222222222222222222222222222','block_number'=>123,'block_timestamp'=>'2026-09-21 20:01:00','raw_response'=>['fixture'=>true]]);}
function solB58(int $byte,int $length=32):string{return Base58::encode(str_repeat(chr($byte),$length));}
function solanaConfig():array{return [
  [
    'chain'=>'SOLANA','network'=>'mainnet-beta','asset'=>'SOL','kind'=>'native','decimals'=>9,
    'rpc_url'=>'https://sol.example','genesis_hash'=>solB58(0x66),'commitment'=>'finalized',
  ],
  [
    'chain'=>'SOLANA','network'=>'mainnet-beta','asset'=>'USDC','kind'=>'token','decimals'=>6,
    'mint'=>solB58(0x44),'rpc_url'=>'https://sol.example','genesis_hash'=>solB58(0x66),'commitment'=>'finalized',
  ],
];}
function solanaBody(string $ref='sol_order_1'):array{return ['external_reference'=>$ref,'chain'=>'SOLANA','asset'=>'SOL','expected_amount_raw'=>'1000000000','receiver_address'=>solB58(0x22),'fiat_currency'=>'USD','fiat_amount'=>'150.00'];}
function bitcoinConfig():array{return [[
  'chain'=>'BITCOIN','network'=>'mainnet','asset'=>'BTC','kind'=>'native','decimals'=>8,
  'rpc_url'=>'https://btc.example','rpc_chain'=>'main','confirmations'=>2,
]];}
function bitcoinBody(string $ref='btc_order_1'):array{return ['external_reference'=>$ref,'chain'=>'BITCOIN','asset'=>'BTC','expected_amount_raw'=>'12500000','receiver_address'=>'1BoatSLRHtKNngkdXEeobR76b53LETtpyT','fiat_currency'=>'USD','fiat_amount'=>'15000.00'];}
function quoteRateConfig():array{return [
  ['id'=>'price-a','type'=>'fixed','rates'=>['USDT/USD'=>'1.00']],
  ['id'=>'price-b','type'=>'fixed','rates'=>['USDT/USD'=>'1.00']],
  ['id'=>'price-outlier','type'=>'fixed','rates'=>['USDT/USD'=>'5.00']],
];}

$s=new Suite();
$s->run('health is public and minimal',function($t){$f=fixture();$r=$f['app']->handle(req('GET','/health'));$t->same(200,$r->status);$t->same(true,$r->body['ok']);$t->same(false,array_key_exists('api_key',$r->body));});
$s->run('v1 requires bearer authentication',function($t){$f=fixture();$r=$f['app']->handle(req('GET','/v1/payments/nope'));$t->same(401,$r->status);$t->same('unauthorized',$r->body['error']['code']);});
$s->run('explicit insecure dev mode can bypass auth',function($t){$f=fixture(cfg('',true));$r=$f['app']->handle(req('GET','/v1/payments/nope'));$t->same(404,$r->status);$t->same('payment_not_found',$r->body['error']['code']);});
$s->run('safe config rejects missing api key by default',function($t){$thrown=false;try{cfg('',false)->assertSafe();}catch(RuntimeException){$thrown=true;}$t->true($thrown);});
$s->run('create requires idempotency key',function($t){$f=fixture();$r=$f['app']->handle(req('POST','/v1/payments',createBody(),auth()));$t->same(400,$r->status);$t->same('invalid_idempotency_key',$r->body['error']['code']);});
$s->run('create returns payment and stores idempotency record',function($t){$f=fixture();$h=auth()+['Idempotency-Key'=>'create-1'];$r=$f['app']->handle(req('POST','/v1/payments',createBody(),$h));$t->same(201,$r->status);$t->same('waiting_payment',$r->body['data']['status']);$t->same('order_1',$r->body['data']['external_reference']);$t->same(1,count($f['payments']->rows));$t->same(1,count($f['idem']->rows));});
$s->run('same idempotency key and body replays same payment',function($t){$f=fixture();$h=auth()+['Idempotency-Key'=>'create-1'];$a=$f['app']->handle(req('POST','/v1/payments',createBody(),$h));$b=$f['app']->handle(req('POST','/v1/payments',createBody(),$h));$t->same(200,$b->status);$t->same($a->body['data']['id'],$b->body['data']['id']);$t->same(true,$b->body['meta']['idempotent_replay']);$t->same(1,count($f['payments']->rows));});
$s->run('same idempotency key with different request conflicts',function($t){$f=fixture();$h=auth()+['Idempotency-Key'=>'create-1'];$f['app']->handle(req('POST','/v1/payments',createBody('order_1'),$h));$b=$f['app']->handle(req('POST','/v1/payments',createBody('order_2'),$h));$t->same(409,$b->status);$t->same('idempotency_conflict',$b->body['error']['code']);});
$s->run('external reference also remains idempotent across different request keys',function($t){$f=fixture();$a=$f['app']->handle(req('POST','/v1/payments',createBody(),auth()+['Idempotency-Key'=>'a']));$b=$f['app']->handle(req('POST','/v1/payments',createBody(),auth()+['Idempotency-Key'=>'b']));$t->same(200,$b->status);$t->same($a->body['data']['id'],$b->body['data']['id']);$t->same(1,count($f['payments']->rows));});
$s->run('external reference rejects changed economic terms across different idempotency keys',function($t){
    $f=fixture();
    $first=$f['app']->handle(req('POST','/v1/payments',createBody('order_immut'),auth()+['Idempotency-Key'=>'original']));
    $t->same(201,$first->status);
    $changed=createBody('order_immut');
    $changed['expected_amount_raw']='100000000';
    $conflict=$f['app']->handle(req('POST','/v1/payments',$changed,auth()+['Idempotency-Key'=>'changed-amount']));
    $t->same(409,$conflict->status);
    $t->same('external_reference_conflict',$conflict->body['error']['code']);
    $changed=createBody('order_immut');
    $changed['payment_policy']=['allow_partial'=>true];
    $conflict=$f['app']->handle(req('POST','/v1/payments',$changed,auth()+['Idempotency-Key'=>'changed-policy']));
    $t->same(409,$conflict->status);
    $t->same('external_reference_conflict',$conflict->body['error']['code']);
    $t->same(1,count($f['payments']->rows));
    $t->same(1,count($f['idem']->rows));
});
$s->run('get returns created payment',function($t){$f=fixture();$a=$f['app']->handle(req('POST','/v1/payments',createBody(),auth()+['Idempotency-Key'=>'a']));$id=$a->body['data']['id'];$g=$f['app']->handle(req('GET','/v1/payments/'.$id,[],auth()));$t->same(200,$g->status);$t->same($id,$g->body['data']['id']);});
$s->run('headless submit verifies and settles payment',function($t){$f=fixture();$a=$f['app']->handle(req('POST','/v1/payments',createBody(),auth()+['Idempotency-Key'=>'a']));$id=$a->body['data']['id'];$f['verifier']->queue[]=verified();$r=$f['app']->handle(req('POST','/v1/payments/'.$id.'/transactions',['transaction_hash'=>str_repeat('a',64)],auth()));$t->same(200,$r->status);$t->same(true,$r->body['result']['ok']);$t->same('paid_confirmed',$r->body['data']['status']);$t->same(1,count($f['tx']->rows));$t->same('payment.confirmed',end($f['events']->events)->name);});
$s->run('provider outage maps to 503 without settling',function($t){$f=fixture();$a=$f['app']->handle(req('POST','/v1/payments',createBody(),auth()+['Idempotency-Key'=>'a']));$id=$a->body['data']['id'];$f['verifier']->queue[]=VerificationResult::fromArray(['ok'=>false,'code'=>'tron_api_error']);$r=$f['app']->handle(req('POST','/v1/payments/'.$id.'/transactions',['transaction_hash'=>str_repeat('b',64)],auth()));$t->same(503,$r->status);$t->same(true,$r->body['result']['retryable']);$t->same('waiting_payment',$r->body['data']['status']);});
$s->run('webhook signature matches documented scheme',function($t){$sig=WebhookDispatcher::signature('0123456789abcdef0123456789abcdef','1700000000','{"x":1}');$t->same('v1='.hash_hmac('sha256','1700000000.{"x":1}','0123456789abcdef0123456789abcdef'),$sig);});
$s->run('unknown endpoint returns structured 404',function($t){$f=fixture();$r=$f['app']->handle(req('GET','/v1/nope',[],auth()));$t->same(404,$r->status);$t->same('not_found',$r->body['error']['code']);});

$s->run('assets endpoint exposes configured chain/asset catalog',function($t){
    $f=fixture(cfg('0123456789abcdef0123456789abcdef',false,evmConfig()));
    $r=$f['app']->handle(req('GET','/v1/assets',[],auth()));
    $t->same(200,$r->status);
    $t->same(3,count($r->body['data']));
    $t->same('TRON:USDT',$r->body['data'][0]['id']);
    $t->same('ETHEREUM:USDT',$r->body['data'][1]['id']);
    $t->same('ETHEREUM:ETH',$r->body['data'][2]['id']);
});
$s->run('asset is canonical while legacy token alias remains accepted',function($t){
    $f=fixture(cfg('0123456789abcdef0123456789abcdef',false,evmConfig()));
    $legacy=evmBody('legacy_alias_order');unset($legacy['asset']);$legacy['token']='USDT';
    $created=$f['app']->handle(req('POST','/v1/payments',$legacy,auth()+['Idempotency-Key'=>'legacy-alias']));
    $t->same(201,$created->status);
    $t->same('USDT',$created->body['data']['invoice']['asset']);
    $t->same('USDT',$created->body['data']['invoice']['token']);

    $conflict=evmBody('alias_conflict_order');$conflict['token']='ETH';
    $bad=$f['app']->handle(req('POST','/v1/payments',$conflict,auth()+['Idempotency-Key'=>'alias-conflict']));
    $t->same(422,$bad->status);
    $t->same('asset_alias_conflict',$bad->body['error']['code']);
});
$s->run('headless API creates and settles configured EVM ERC20 payment',function($t){
    $f=fixture(cfg('0123456789abcdef0123456789abcdef',false,evmConfig()));
    $created=$f['app']->handle(req('POST','/v1/payments',evmBody(),auth()+['Idempotency-Key'=>'evm-create-1']));
    $t->same(201,$created->status);
    $t->same('ETHEREUM:USDT',$created->body['data']['invoice']['asset_id']);
    $t->same(6,$created->body['data']['invoice']['token_decimals']);
    $id=$created->body['data']['id'];
    $f['verifier']->queue[]=verifiedEvm();
    $mixed='0x'.strtoupper(str_repeat('b',64));
    $settled=$f['app']->handle(req('POST','/v1/payments/'.$id.'/transactions',['transaction_hash'=>$mixed],auth()));
    $t->same(200,$settled->status);
    $t->same('0x'.str_repeat('b',64),$settled->body['data']['invoice']['transaction_hash']);
    $t->same('paid_confirmed',$settled->body['data']['status']);
});
$s->run('headless API creates and settles configured EVM native payment',function($t){
    $f=fixture(cfg('0123456789abcdef0123456789abcdef',false,evmConfig()));
    $created=$f['app']->handle(req('POST','/v1/payments',nativeBody(),auth()+['Idempotency-Key'=>'native-create-1']));
    $t->same(201,$created->status);
    $t->same('ETHEREUM:ETH',$created->body['data']['invoice']['asset_id']);
    $t->same('ETH',$created->body['data']['invoice']['asset']);
    $t->same(18,$created->body['data']['invoice']['asset_decimals']);
    $id=$created->body['data']['id'];
    $f['verifier']->queue[]=VerificationResult::fromArray([
        'ok'=>true,'amount_raw'=>'1000000000000000000',
        'from_address'=>'0x1111111111111111111111111111111111111111',
        'to_address'=>'0x2222222222222222222222222222222222222222',
        'block_number'=>123,'block_timestamp'=>'2026-09-21 20:01:00','raw_response'=>['fixture'=>true]
    ]);
    $settled=$f['app']->handle(req('POST','/v1/payments/'.$id.'/transactions',['transaction_hash'=>'0x'.str_repeat('c',64)],auth()));
    $t->same(200,$settled->status);
    $t->same('paid_confirmed',$settled->body['data']['status']);
});
$s->run('payment snapshots asset identity and fails closed on later contract drift',function($t){
    $cfgA=cfg('0123456789abcdef0123456789abcdef',false,evmConfig());
    $f=fixture($cfgA);
    $created=$f['app']->handle(req('POST','/v1/payments',evmBody('snapshot_order'),auth()+['Idempotency-Key'=>'snapshot-create']));
    $id=$created->body['data']['id'];
    $payment=$f['payments']->findById($id);
    $t->true(is_string($payment->invoice()->assetFingerprint()) && $payment->invoice()->assetFingerprint()!=='');

    $changed=evmConfig();
    $changed[0]['contract']='0xbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    $cfgB=cfg('0123456789abcdef0123456789abcdef',false,$changed);
    $assetsB=new ConfiguredAssetRegistry($cfgB);
    $serviceB=new PaymentApplicationService($f['payments'],$f['tx'],$f['locks'],$f['clock'],$f['events'],new FakeRegistry($f['verifier']),$assetsB);
    $result=$serviceB->submit(new \CryptoPaymentCore\Application\Command\SubmitTransaction($id,'0x'.str_repeat('d',64)));
    $t->same('manual_review',$result->code);
    $t->same('asset_configuration_changed',$result->payment->invoice()->failureCode());
    $t->same(0,$f['verifier']->calls);
});

$s->run('headless API preserves and settles case-sensitive Solana signature',function($t){
    $f=fixture(cfg('0123456789abcdef0123456789abcdef',false,[],solanaConfig()));
    $assets=$f['app']->handle(req('GET','/v1/assets',[],auth()));
    $t->same(200,$assets->status);
    $t->same(3,count($assets->body['data']));
    $t->same('SOLANA:SOL',$assets->body['data'][1]['id']);
    $t->same('SOLANA:USDC',$assets->body['data'][2]['id']);

    $created=$f['app']->handle(req('POST','/v1/payments',solanaBody(),auth()+['Idempotency-Key'=>'sol-create-1']));
    $t->same(201,$created->status);
    $id=$created->body['data']['id'];
    $signature=solB58(0x7f,64);
    $t->true($signature!==strtolower($signature));
    $f['verifier']->queue[]=VerificationResult::fromArray([
      'ok'=>true,'amount_raw'=>'1000000000','from_address'=>solB58(0x11),
      'to_address'=>solB58(0x22),'block_number'=>1234,'block_timestamp'=>'2026-09-21 20:01:00',
      'raw_response'=>['fixture'=>true],
    ]);
    $settled=$f['app']->handle(req('POST','/v1/payments/'.$id.'/transactions',['transaction_hash'=>$signature],auth()));
    $t->same(200,$settled->status);
    $t->same($signature,$settled->body['data']['invoice']['transaction_hash']);
    $t->same('paid_confirmed',$settled->body['data']['status']);
});

$s->run('headless API creates and settles Bitcoin UTXO payment',function($t){
    $f=fixture(cfg('0123456789abcdef0123456789abcdef',false,[],[],bitcoinConfig()));
    $created=$f['app']->handle(req('POST','/v1/payments',bitcoinBody(),auth()+['Idempotency-Key'=>'btc-create-1']));
    $t->same(201,$created->status);
    $t->same('BITCOIN:BTC',$created->body['data']['invoice']['asset_id']);
    $id=$created->body['data']['id'];
    $txid=str_repeat('a',64);
    $f['verifier']->queue[]=VerificationResult::fromArray([
      'ok'=>true,'amount_raw'=>'12500000','from_address'=>'',
      'to_address'=>'1BoatSLRHtKNngkdXEeobR76b53LETtpyT','block_number'=>899998,
      'block_timestamp'=>'2026-09-21 20:01:00','confirmations'=>3,'raw_response'=>['fixture'=>true],
    ]);
    $settled=$f['app']->handle(req('POST','/v1/payments/'.$id.'/transactions',['transaction_hash'=>strtoupper($txid)],auth()));
    $t->same(200,$settled->status);
    $t->same($txid,$settled->body['data']['invoice']['transaction_hash']);
    $t->same('paid_confirmed',$settled->body['data']['status']);
});

$s->run('receiving-address inventory allocates one-time address when receiver is omitted',function($t){
    $f=fixture();
    $registered=$f['app']->handle(req('POST','/v1/receiving-addresses',[
      'chain'=>'TRON','asset'=>'USDT','address'=>'412222222222222222222222222222222222222222','label'=>'primary-1'
    ],auth()));
    $t->same(201,$registered->status);
    $t->same('available',$registered->body['data']['status']);

    $body=createBody('pool_order');unset($body['receiver_address']);
    $created=$f['app']->handle(req('POST','/v1/payments',$body,auth()+['Idempotency-Key'=>'pool-create']));
    $t->same(201,$created->status);
    $t->same('412222222222222222222222222222222222222222',$created->body['data']['invoice']['receiver_address']);
    $assignment=$f['receiving']->findByPaymentId($created->body['data']['id']);
    $t->same('assigned',$assignment['status']);
});
$s->run('assigned receiving address is never automatically reused',function($t){
    $f=fixture();
    $f['app']->handle(req('POST','/v1/receiving-addresses',[
      'chain'=>'TRON','asset'=>'USDT','address'=>'412222222222222222222222222222222222222222'
    ],auth()));
    $a=createBody('pool_a');unset($a['receiver_address']);
    $first=$f['app']->handle(req('POST','/v1/payments',$a,auth()+['Idempotency-Key'=>'pool-a']));
    $t->same(201,$first->status);
    $b=createBody('pool_b');unset($b['receiver_address']);
    $second=$f['app']->handle(req('POST','/v1/payments',$b,auth()+['Idempotency-Key'=>'pool-b']));
    $t->same(409,$second->status);
    $t->same('receiving_address_unavailable',$second->body['error']['code']);
});
$s->run('receiving-address allocation fails closed across network drift',function($t){
    $cfg=cfg();
    $f=fixture($cfg);
    $f['receiving']->register('TRON','USDT','wrong-network','413333333333333333333333333333333333333333',null,$f['clock']->now());
    $body=createBody('network_drift_inventory');unset($body['receiver_address']);
    $r=$f['app']->handle(req('POST','/v1/payments',$body,auth()+['Idempotency-Key'=>'network-drift-inventory']));
    $t->same(409,$r->status);
    $t->same('receiving_address_unavailable',$r->body['error']['code']);
    $t->same('available',array_values($f['receiving']->rows)[0]['status']);
});
$s->run('receiving address registration validates the selected chain',function($t){
    $f=fixture();
    $bad=$f['app']->handle(req('POST','/v1/receiving-addresses',[
      'chain'=>'TRON','asset'=>'USDT','address'=>'not-a-tron-address'
    ],auth()));
    $t->same(422,$bad->status);
    $t->same('invalid_receiver_address',$bad->body['error']['code']);
});
$s->run('assigned address cannot be retired',function($t){
    $f=fixture();
    $registered=$f['app']->handle(req('POST','/v1/receiving-addresses',[
      'chain'=>'TRON','asset'=>'USDT','address'=>'412222222222222222222222222222222222222222'
    ],auth()));
    $id=$registered->body['data']['id'];
    $body=createBody('retire_assigned');unset($body['receiver_address']);
    $f['app']->handle(req('POST','/v1/payments',$body,auth()+['Idempotency-Key'=>'retire-assigned']));
    $retire=$f['app']->handle(req('POST','/v1/receiving-addresses/'.$id.'/retire',[],auth()));
    $t->same(409,$retire->status);
});

$s->run('bulk receiving-address import validates entire request before persistence',function($t){
    $f=fixture();
    $bad=$f['app']->handle(req('POST','/v1/receiving-addresses/bulk',[
      'chain'=>'TRON','asset'=>'USDT','addresses'=>[
        ['address'=>'413333333333333333333333333333333333333333','label'=>'bulk-1'],
        ['address'=>'not-a-tron-address','label'=>'bad'],
      ],
    ],auth()));
    $t->same(422,$bad->status);
    $t->same(0,count($f['receiving']->rows));

    $good=$f['app']->handle(req('POST','/v1/receiving-addresses/bulk',[
      'chain'=>'TRON','asset'=>'USDT','addresses'=>[
        ['address'=>'413333333333333333333333333333333333333333','label'=>'bulk-1'],
        ['address'=>'414444444444444444444444444444444444444444','label'=>'bulk-2'],
      ],
    ],auth()));
    $t->same(201,$good->status);
    $t->same(2,$good->body['data']['created']);
    $t->same(0,$good->body['data']['existing']);
    $t->same(2,$good->body['data']['inventory']['available']);
});
$s->run('bulk receiving-address import reports existing rows without duplicating inventory',function($t){
    $f=fixture();
    $f['app']->handle(req('POST','/v1/receiving-addresses',[
      'chain'=>'TRON','asset'=>'USDT','address'=>'413333333333333333333333333333333333333333'
    ],auth()));
    $r=$f['app']->handle(req('POST','/v1/receiving-addresses/bulk',[
      'chain'=>'TRON','asset'=>'USDT','addresses'=>[
        ['address'=>'413333333333333333333333333333333333333333'],
        ['address'=>'414444444444444444444444444444444444444444'],
      ],
    ],auth()));
    $t->same(1,$r->body['data']['created']);
    $t->same(1,$r->body['data']['existing']);
    $t->same(2,count($f['receiving']->rows));
});
$s->run('receiving-address summary exposes threshold state without inventing alerts when disabled',function($t){
    $f=fixture(cfg('0123456789abcdef0123456789abcdef',false,[],[],[],[],2,300,120,0,1));
    $f['app']->handle(req('POST','/v1/receiving-addresses/bulk',[
      'chain'=>'TRON','asset'=>'USDT','addresses'=>[
        ['address'=>'413333333333333333333333333333333333333333'],
        ['address'=>'414444444444444444444444444444444444444444'],
      ],
    ],auth()));
    $r=$f['app']->handle(req('GET','/v1/receiving-addresses/summary',[],auth()));
    $t->same(200,$r->status);
    $t->same(1,count($r->body['data']));
    $row=$r->body['data'][0];
    $t->same(2,$row['available']);$t->same(1,$row['low_threshold']);
    $t->same(true,$row['alerts_enabled']);$t->same(false,$row['low']);
});
$s->run('low-stock alert counts only the active network pool',function($t){
    $f=fixture(cfg('0123456789abcdef0123456789abcdef',false,[],[],[],[],2,300,120,0,1));
    $f['receiving']->register('TRON','USDT','wrong-network','416666666666666666666666666666666666666666',null,$f['clock']->now());
    $f['receiving']->register('TRON','USDT','mainnet','413333333333333333333333333333333333333333',null,$f['clock']->now());
    $f['receiving']->register('TRON','USDT','mainnet','414444444444444444444444444444444444444444',null,$f['clock']->now());
    $body=createBody('network_low_alert');unset($body['receiver_address']);
    $r=$f['app']->handle(req('POST','/v1/payments',$body,auth()+['Idempotency-Key'=>'network-low-alert']));
    $t->same(201,$r->status);
    $low=array_values(array_filter($f['events']->events,fn($e)=>$e->name==='receiving_address.inventory_low'));
    $t->same(1,count($low));
    $t->same(1,$low[0]->payload['available']);
});
$s->run('inventory reserve emits low and depleted operational events at configured thresholds',function($t){
    $f=fixture(cfg('0123456789abcdef0123456789abcdef',false,[],[],[],[],2,300,120,0,1));
    $f['app']->handle(req('POST','/v1/receiving-addresses/bulk',[
      'chain'=>'TRON','asset'=>'USDT','addresses'=>[
        ['address'=>'413333333333333333333333333333333333333333'],
        ['address'=>'414444444444444444444444444444444444444444'],
      ],
    ],auth()));

    $a=createBody('low_pool_a');unset($a['receiver_address']);
    $first=$f['app']->handle(req('POST','/v1/payments',$a,auth()+['Idempotency-Key'=>'low-pool-a']));
    $t->same(201,$first->status);
    $names=array_map(fn($e)=>$e->name,$f['events']->events);
    $t->true(in_array('receiving_address.inventory_low',$names,true));

    $b=createBody('low_pool_b');unset($b['receiver_address']);
    $second=$f['app']->handle(req('POST','/v1/payments',$b,auth()+['Idempotency-Key'=>'low-pool-b']));
    $t->same(201,$second->status);
    $names=array_map(fn($e)=>$e->name,$f['events']->events);
    $t->true(in_array('receiving_address.inventory_depleted',$names,true));

    $summary=$f['app']->handle(req('GET','/v1/receiving-addresses/summary',[],auth()));
    $t->same(0,$summary->body['data'][0]['available']);
    $t->same(true,$summary->body['data'][0]['low']);
});
$s->run('receiving-address export is an audit snapshot and preserves assignment state',function($t){
    $f=fixture();
    $f['app']->handle(req('POST','/v1/receiving-addresses/bulk',[
      'chain'=>'TRON','asset'=>'USDT','addresses'=>[
        ['address'=>'413333333333333333333333333333333333333333','label'=>'export-a'],
        ['address'=>'414444444444444444444444444444444444444444','label'=>'export-b'],
      ],
    ],auth()));
    $body=createBody('export_assigned');unset($body['receiver_address']);
    $created=$f['app']->handle(req('POST','/v1/payments',$body,auth()+['Idempotency-Key'=>'export-assigned']));
    $export=$f['app']->handle(req('GET','/v1/receiving-addresses/export',[],auth()));
    $t->same(200,$export->status);
    $t->same(1,$export->body['data']['version']);
    $t->same(2,count($export->body['data']['addresses']));
    $assigned=array_values(array_filter($export->body['data']['addresses'],fn($row)=>$row['status']==='assigned'));
    $t->same(1,count($assigned));
    $t->same($created->body['data']['id'],$assigned[0]['assigned_payment_id']);
    $t->true(str_contains($export->body['data']['note'],'Audit snapshot only'));
});
$s->run('bulk request rejects duplicate addresses inside one payload',function($t){
    $f=fixture();
    $r=$f['app']->handle(req('POST','/v1/receiving-addresses/bulk',[
      'chain'=>'TRON','asset'=>'USDT','addresses'=>[
        ['address'=>'413333333333333333333333333333333333333333'],
        ['address'=>'413333333333333333333333333333333333333333'],
      ],
    ],auth()));
    $t->same(422,$r->status);$t->same('duplicate_address',$r->body['error']['code']);
    $t->same(0,count($f['receiving']->rows));
});

$s->run('TRON Base58 and hex receiver forms share one canonical direct-payment identity',function($t){
    $f=fixture();
    $hex='412222222222222222222222222222222222222222';
    $body=createBody('tron_canonical_direct');
    $body['receiver_address']=\CryptoPaymentCore\Tron\AddressCodec::hexToBase58Check($hex);
    $first=$f['app']->handle(req('POST','/v1/payments',$body,auth()+['Idempotency-Key'=>'tron-encoded-1']));
    $t->same(201,$first->status);
    $t->same($hex,$first->body['data']['invoice']['receiver_address']);
    $body['receiver_address']=$hex;
    $second=$f['app']->handle(req('POST','/v1/payments',$body,auth()+['Idempotency-Key'=>'tron-encoded-2']));
    $t->same(200,$second->status);
    $t->same($first->body['data']['id'],$second->body['data']['id']);
});
$s->run('EVM receiver case variants collapse to canonical inventory identity',function($t){
    $f=fixture(cfg('0123456789abcdef0123456789abcdef',false,evmConfig()));
    $upper='0x'.str_repeat('A',40);$lower='0x'.str_repeat('a',40);
    $first=$f['app']->handle(req('POST','/v1/receiving-addresses/bulk',[
      'chain'=>'ETHEREUM','asset'=>'USDT','addresses'=>[['address'=>$upper]]
    ],auth()));
    $t->same(201,$first->status);
    $t->same(1,$first->body['data']['created']);
    $t->same($lower,$first->body['data']['addresses'][0]['address']);
    $second=$f['app']->handle(req('POST','/v1/receiving-addresses/bulk',[
      'chain'=>'ETHEREUM','asset'=>'USDT','addresses'=>[['address'=>$lower]]
    ],auth()));
    $t->same(0,$second->body['data']['created']);
    $t->same(1,$second->body['data']['existing']);
    $t->same(1,count($f['receiving']->rows));
});
$s->run('bulk import refuses equivalent on-chain addresses within one payload',function($t){
    $f=fixture(cfg('0123456789abcdef0123456789abcdef',false,evmConfig()));
    $r=$f['app']->handle(req('POST','/v1/receiving-addresses/bulk',[
      'chain'=>'ETHEREUM','asset'=>'USDT','addresses'=>[
        ['address'=>'0x'.str_repeat('A',40)],['address'=>'0x'.str_repeat('a',40)]
      ]
    ],auth()));
    $t->same(422,$r->status);
    $t->same('duplicate_address',$r->body['error']['code']);
    $t->same(0,count($f['receiving']->rows));
});
$s->run('watch-only derivation API exposes source cursor without descriptor material',function($t){
    $replenisher=new FakeReceivingReplenisher();
    $replenisher->statusRows=[[
      'chain'=>'BITCOIN','asset'=>'BTC','network'=>'mainnet','source_type'=>'bitcoin_core_descriptor',
      'initialized'=>true,'descriptor_fingerprint'=>str_repeat('a',64),'next_index'=>20,
    ]];
    $f=fixture(null,$replenisher);
    $r=$f['app']->handle(req('GET','/v1/receiving-addresses/derivation-sources',[],auth()));
    $t->same(200,$r->status);$t->same(20,$r->body['data'][0]['next_index']);
    $encoded=json_encode($r->body,JSON_THROW_ON_ERROR);
    $t->same(false,str_contains($encoded,'xpub'));
    $t->same(false,str_contains($encoded,'receiving_descriptor'));
});
$s->run('watch-only derivation API delegates bounded replenishment request',function($t){
    $replenisher=new FakeReceivingReplenisher();
    $replenisher->result=[
      'chain'=>'BITCOIN','asset'=>'BTC','network'=>'mainnet','source_type'=>'bitcoin_core_descriptor',
      'descriptor_fingerprint'=>str_repeat('b',64),'start_index'=>0,'end_index'=>19,'next_index'=>20,
      'requested'=>20,'created'=>20,'existing'=>0,'inventory'=>['available'=>20,'assigned'=>0,'retired'=>0,'total'=>20],
      'addresses'=>[],
    ];
    $f=fixture(null,$replenisher);
    $r=$f['app']->handle(req('POST','/v1/receiving-addresses/derive',[
      'chain'=>'bitcoin','asset'=>'btc','count'=>20
    ],auth()));
    $t->same(201,$r->status);$t->same(20,$r->body['data']['created']);
    $t->same(['chain'=>'BITCOIN','asset'=>'BTC','count'=>20],$replenisher->calls[0]);
});
$s->run('watch-only derivation API maps unsafe private descriptor rejection to 422',function($t){
    $replenisher=new FakeReceivingReplenisher();
    $replenisher->error=new ReceivingAddressDerivationException('private_keys_forbidden','Receiving descriptors must not contain private keys.');
    $f=fixture(null,$replenisher);
    $r=$f['app']->handle(req('POST','/v1/receiving-addresses/derive',[
      'chain'=>'BITCOIN','asset'=>'BTC','count'=>5
    ],auth()));
    $t->same(422,$r->status);
    $t->same('receiving_derivation_private_keys_forbidden',$r->body['error']['code']);
});
$s->run('authenticated EVM preset catalog exposes reviewed identity without runtime RPC configuration',function($t){
    $f=fixture(cfg('0123456789abcdef0123456789abcdef',false,[],[],[],[],2,300,120,0,0,[],[
      ['preset'=>'ethereum-usdc','rpc_url'=>'https://private-rpc.example','confirmations'=>12],
    ]));
    $r=$f['app']->handle(req('GET','/v1/evm-presets',[],auth()));
    $t->same(200,$r->status);
    $t->same(EvmPresetCatalog::VERSION,$r->body['data']['catalog_version']);
    $t->same(EvmPresetCatalog::REVIEWED_ON,$r->body['data']['reviewed_on']);
    $t->same(7,count($r->body['data']['presets']));
    $encoded=json_encode($r->body,JSON_THROW_ON_ERROR);
    $t->same(false,str_contains($encoded,'private-rpc.example'));
    $t->same(false,str_contains($encoded,'confirmations'));
    $t->true(str_contains($encoded,'ethereum-usdc'));
});
$s->run('quote API fails closed when no rate providers are configured',function($t){
    $f=fixture();
    $r=$f['app']->handle(req('POST','/v1/quotes',[
      'chain'=>'TRON','asset'=>'USDT','fiat_currency'=>'USD','fiat_amount'=>'12.50'
    ],auth()+['Idempotency-Key'=>'quote-none']));
    $t->same(503,$r->status);$t->same('quote_unavailable',$r->body['error']['code']);
});
$s->run('quote API locks multi-source price and replays idempotently',function($t){
    $f=fixture(cfg('0123456789abcdef0123456789abcdef',false,[],[],[],quoteRateConfig(),2,300,120,0));
    $body=['chain'=>'TRON','asset'=>'USDT','fiat_currency'=>'USD','fiat_amount'=>'12.50'];
    $h=auth()+['Idempotency-Key'=>'quote-1'];
    $q=$f['app']->handle(req('POST','/v1/quotes',$body,$h));
    $t->same(201,$q->status);$t->same('1',$q->body['data']['fiat_per_asset_rate']);
    $t->same('12500000',$q->body['data']['expected_amount_raw']);
    $t->same(2,count($q->body['data']['sources']));$t->same(1,count($q->body['data']['rejected_sources']));
    $again=$f['app']->handle(req('POST','/v1/quotes',$body,$h));
    $t->same(200,$again->status);$t->same($q->body['data']['id'],$again->body['data']['id']);
    $changed=$body;$changed['fiat_amount']='13.00';
    $conflict=$f['app']->handle(req('POST','/v1/quotes',$changed,$h));
    $t->same(409,$conflict->status);$t->same('idempotency_conflict',$conflict->body['error']['code']);
});
$s->run('payment can consume locked quote exactly once without caller-side crypto math',function($t){
    $f=fixture(cfg('0123456789abcdef0123456789abcdef',false,[],[],[],quoteRateConfig(),2,300,120,0));
    $q=$f['app']->handle(req('POST','/v1/quotes',[
      'chain'=>'TRON','asset'=>'USDT','fiat_currency'=>'USD','fiat_amount'=>'12.50'
    ],auth()+['Idempotency-Key'=>'quote-pay']));
    $quoteId=$q->body['data']['id'];
    $body=[
      'external_reference'=>'quoted_order_1','chain'=>'TRON','asset'=>'USDT','quote_id'=>$quoteId,
      'receiver_address'=>'412222222222222222222222222222222222222222'
    ];
    $p=$f['app']->handle(req('POST','/v1/payments',$body,auth()+['Idempotency-Key'=>'quoted-payment']));
    $t->same(201,$p->status);$t->same($quoteId,$p->body['data']['invoice']['quote_id']);
    $t->same('12500000',$p->body['data']['invoice']['expected_amount_raw']);
    $t->same('USD',$p->body['data']['invoice']['fiat_currency']);$t->same('12.50',$p->body['data']['invoice']['fiat_amount']);
    $qGet=$f['app']->handle(req('GET','/v1/quotes/'.$quoteId,[],auth()));
    $t->same('consumed',$qGet->body['data']['status']);$t->same($p->body['data']['id'],$qGet->body['data']['consumed_payment_id']);

    $body['external_reference']='quoted_order_2';
    $second=$f['app']->handle(req('POST','/v1/payments',$body,auth()+['Idempotency-Key'=>'quoted-payment-2']));
    $t->same(409,$second->status);$t->same('quote_already_consumed',$second->body['error']['code']);
});
$s->run('expired quote cannot create a payment',function($t){
    $f=fixture(cfg('0123456789abcdef0123456789abcdef',false,[],[],[],quoteRateConfig(),2,300,10,0));
    $q=$f['app']->handle(req('POST','/v1/quotes',[
      'chain'=>'TRON','asset'=>'USDT','fiat_currency'=>'USD','fiat_amount'=>'1.00'
    ],auth()+['Idempotency-Key'=>'quote-expire']));
    $f['clock']->value=$f['clock']->value->modify('+11 seconds');
    $p=$f['app']->handle(req('POST','/v1/payments',[
      'external_reference'=>'expired_quote_order','chain'=>'TRON','asset'=>'USDT','quote_id'=>$q->body['data']['id'],
      'receiver_address'=>'412222222222222222222222222222222222222222'
    ],auth()+['Idempotency-Key'=>'expired-quote-payment']));
    $t->same(409,$p->status);$t->same('quote_expired',$p->body['error']['code']);
});

$s->run('HTTP JSON rate provider preserves decimal strings and URL maps',function($t){
    $http=new QueueRateHttp();
    $http->queue[]=new \CryptoPaymentCore\Http\HttpResponse(200,'{"data":{"price":"2500.125"}}');
    $p=new HttpJsonRateProvider($http,'http-price','https://rates.example/{asset}/{fiat}','data.price',[],['ETH'=>'ETH-USD'],['USD'=>'usd'],5);
    $o=$p->fetch('ETHEREUM','ETH','USD',new DateTimeImmutable('2026-10-06T05:00:00+00:00'));
    $t->same('2500.125',$o->fiatPerAsset);
    $t->same('https://rates.example/ETH-USD/usd',$http->urls[0]);
});
$s->run('HTTP JSON rate provider rejects binary-float JSON prices',function($t){
    $http=new QueueRateHttp();
    $http->queue[]=new \CryptoPaymentCore\Http\HttpResponse(200,'{"price":2500.125}');
    $p=new HttpJsonRateProvider($http,'float-price','https://rates.example/ETH/USD','price');
    $thrown=false;try{$p->fetch('ETHEREUM','ETH','USD',new DateTimeImmutable('2026-10-06T05:00:00+00:00'));}catch(RuntimeException){$thrown=true;}
    $t->same(true,$thrown);
});

$s->run('authenticated payment-request endpoint emits ERC-681 for EVM native payment',function($t){
    $f=fixture(cfg('0123456789abcdef0123456789abcdef',false,evmConfig()));
    $created=$f['app']->handle(req('POST','/v1/payments',nativeBody('uri_order'),auth()+['Idempotency-Key'=>'uri-order']));
    $id=$created->body['data']['id'];
    $r=$f['app']->handle(req('GET','/v1/payments/'.$id.'/payment-request',[],auth()));
    $t->same(200,$r->status);
    $t->same('ERC-681',$r->body['data']['uri_standard']);
    $t->same('ethereum:0x2222222222222222222222222222222222222222@1?value=1000000000000000000',$r->body['data']['wallet_uri']);
});
$s->run('checkout session exposes high-entropy public view without API key or merchant reference',function($t){
    $f=fixture();
    $p=$f['app']->handle(req('POST','/v1/payments',createBody('private_order_reference'),auth()+['Idempotency-Key'=>'checkout-payment']));
    $paymentId=$p->body['data']['id'];

    $session=$f['app']->handle(req('POST','/v1/checkout-sessions',[
      'payment_id'=>$paymentId,'label'=>'Spatial Flow','message'=>'Complete payment'
    ],auth()+['Idempotency-Key'=>'checkout-session-1']));
    $t->same(201,$session->status);
    $token=$session->body['data']['public_token'];
    $t->true(strlen($token)>=32);
    $t->same($paymentId,$session->body['data']['payment_id']);

    $public=$f['app']->handle(req('GET','/public/checkout-sessions/'.$token));
    $t->same(200,$public->status);
    $t->same('open',$public->body['data']['status']);
    $t->same(false,array_key_exists('public_token',$public->body['data']));
    $t->same(false,array_key_exists('payment_id',$public->body['data']));
    $encoded=json_encode($public->body,JSON_THROW_ON_ERROR);
    $t->same(false,str_contains($encoded,'private_order_reference'));
    $t->same('address_only',$public->body['data']['payment_request']['uri_standard']);
    $t->same('412222222222222222222222222222222222222222',$public->body['data']['payment_request']['qr_payload']);
    $t->same('trust_wallet',$public->body['data']['payment_request']['wallet_launches'][0]['id']);
    $t->same(
        'https://link.trustwallet.com/send?asset=c195_tTR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t&address=TD5gsCwxykWsLN9aPrq2TAfNjByuZKYp4E&amount=12.5',
        $public->body['data']['payment_request']['wallet_launches'][0]['url']
    );
});
$s->run('checkout session creation is idempotent and changed body conflicts',function($t){
    $f=fixture();
    $p=$f['app']->handle(req('POST','/v1/payments',createBody('checkout_idem_order'),auth()+['Idempotency-Key'=>'checkout-idem-payment']));
    $body=['payment_id'=>$p->body['data']['id'],'label'=>'Store'];
    $h=auth()+['Idempotency-Key'=>'checkout-idem-session'];
    $a=$f['app']->handle(req('POST','/v1/checkout-sessions',$body,$h));
    $b=$f['app']->handle(req('POST','/v1/checkout-sessions',$body,$h));
    $t->same(201,$a->status);$t->same(200,$b->status);
    $t->same($a->body['data']['id'],$b->body['data']['id']);
    $changed=$body;$changed['label']='Other Store';
    $bad=$f['app']->handle(req('POST','/v1/checkout-sessions',$changed,$h));
    $t->same(409,$bad->status);$t->same('idempotency_conflict',$bad->body['error']['code']);
});
$s->run('checkout session TTL is capped by payment effective expiry',function($t){
    $f=fixture();
    $body=createBody('checkout_cap_order');
    $body['payment_policy']=['expires_in_seconds'=>300,'grace_period_seconds'=>60];
    $p=$f['app']->handle(req('POST','/v1/payments',$body,auth()+['Idempotency-Key'=>'checkout-cap-payment']));
    $session=$f['app']->handle(req('POST','/v1/checkout-sessions',[
      'payment_id'=>$p->body['data']['id'],'ttl_seconds'=>3600
    ],auth()+['Idempotency-Key'=>'checkout-cap-session']));
    $t->same('2026-09-21T20:06:00+00:00',$session->body['data']['expires_at']);
});
$s->run('expired checkout session disables wallet and QR payload while leaving payment untouched',function($t){
    $f=fixture(cfg('0123456789abcdef0123456789abcdef',false,evmConfig()));
    $p=$f['app']->handle(req('POST','/v1/payments',nativeBody('checkout_expiry_order'),auth()+['Idempotency-Key'=>'checkout-exp-payment']));
    $s=$f['app']->handle(req('POST','/v1/checkout-sessions',[
      'payment_id'=>$p->body['data']['id'],'ttl_seconds'=>30
    ],auth()+['Idempotency-Key'=>'checkout-exp-session']));
    $token=$s->body['data']['public_token'];
    $f['clock']->value=$f['clock']->value->modify('+31 seconds');
    $public=$f['app']->handle(req('GET','/public/checkout-sessions/'.$token));
    $t->same(200,$public->status);$t->same('expired',$public->body['data']['status']);
    $t->same(false,$public->body['data']['payment_request']['payable']);
    $t->same(null,$public->body['data']['payment_request']['wallet_uri']);
    $t->same([],$public->body['data']['payment_request']['wallet_launches']);
    $t->same(null,$public->body['data']['payment_request']['qr_payload']);
    $t->same('waiting_payment',$public->body['data']['payment_status']);
});
$s->run('completed payment automatically closes public checkout request',function($t){
    $f=fixture();
    $p=$f['app']->handle(req('POST','/v1/payments',createBody('checkout_done_order'),auth()+['Idempotency-Key'=>'checkout-done-payment']));
    $id=$p->body['data']['id'];
    $s=$f['app']->handle(req('POST','/v1/checkout-sessions',['payment_id'=>$id],auth()+['Idempotency-Key'=>'checkout-done-session']));
    $token=$s->body['data']['public_token'];
    $f['verifier']->queue[]=verified();
    $f['app']->handle(req('POST','/v1/payments/'.$id.'/transactions',['transaction_hash'=>str_repeat('9',64)],auth()));
    $public=$f['app']->handle(req('GET','/public/checkout-sessions/'.$token));
    $t->same('completed',$public->body['data']['status']);
    $t->same(false,$public->body['data']['payment_request']['payable']);
    $t->same([],$public->body['data']['payment_request']['wallet_launches']);
    $t->same(null,$public->body['data']['payment_request']['qr_payload']);
});
$s->run('browser checkout shell is public token-safe and same-origin only',function($t){
    $f=fixture();
    $p=$f['app']->handle(req('POST','/v1/payments',createBody('browser_private_reference'),auth()+['Idempotency-Key'=>'browser-payment']));
    $session=$f['app']->handle(req('POST','/v1/checkout-sessions',[
      'payment_id'=>$p->body['data']['id'],'label'=>'Browser Store','message'=>'Pay securely'
    ],auth()+['Idempotency-Key'=>'browser-session']));
    $token=$session->body['data']['public_token'];
    $browser=$f['app']->handle(req('GET','/checkout/'.$token));
    $t->same(200,$browser->status);
    $t->same('text/html; charset=utf-8',$browser->headers['Content-Type']);
    $t->same('no-store, max-age=0',$browser->headers['Cache-Control']);
    $t->same('no-referrer',$browser->headers['Referrer-Policy']);
    $t->same('DENY',$browser->headers['X-Frame-Options']);
    $t->true(str_contains($browser->headers['Content-Security-Policy'],"default-src 'none'"));
    $t->true(is_string($browser->body));
    $t->same(false,str_contains($browser->body,$token));
    $t->same(false,str_contains($browser->body,'browser_private_reference'));
    $t->same(false,str_contains($browser->body,'https://'));
    $t->true(str_contains($browser->body,'/assets/vendor/qrcodegen.min.js'));
    $t->true(str_contains($browser->body,'/assets/checkout.js'));
    $t->true(str_contains($browser->body,'id="wallet-options"'));
    $public=$f['app']->handle(req('GET','/public/checkout-sessions/'.$token));
    $t->same('no-store, max-age=0',$public->headers['Cache-Control']);
    $t->same('no-referrer',$public->headers['Referrer-Policy']);
});

exit($s->finish());
