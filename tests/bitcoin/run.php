<?php
require_once dirname(__DIR__, 2) . '/runtime/autoload.php';

use CryptoPaymentCore\Bitcoin\AddressCodec;
use CryptoPaymentCore\Bitcoin\BitcoinAmount;
use CryptoPaymentCore\Bitcoin\BitcoinNetworkConfig;
use CryptoPaymentCore\Bitcoin\BitcoinUtxoVerifier;
use CryptoPaymentCore\Bitcoin\TransactionReference;
use CryptoPaymentCore\Chain\VerificationRequest;
use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Http\HttpClientException;
use CryptoPaymentCore\Http\HttpResponse;
use CryptoPaymentRuntime\Asset\ConfiguredAssetRegistry;
use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Verifier\ConfiguredVerifierRegistry;

final class BitcoinQueueHttp implements HttpClient {
    public array $queue=[];public array $calls=[];
    public function get(string $url,array $headers=[],int $timeoutSeconds=20):HttpResponse{throw new HttpClientException('GET not expected.');}
    public function postJson(string $url,array $payload,array $headers=[],int $timeoutSeconds=20):HttpResponse{
        $this->calls[]=array('url'=>$url,'payload'=>$payload,'headers'=>$headers);
        if(!$this->queue)throw new HttpClientException('No response queued.');
        $next=array_shift($this->queue);if($next instanceof Throwable)throw $next;return $next;
    }
}
final class BitcoinSuite{
    private int $p=0,$f=0;
    public function run(string $n,callable $fn):void{try{$fn($this);$this->p++;echo "PASS  $n\n";}catch(Throwable $e){$this->f++;echo "FAIL  $n\n      {$e->getMessage()}\n";}}
    public function same(mixed $e,mixed $a,string $m=''):void{if($e!==$a)throw new RuntimeException(($m?$m.' — ':'').'expected '.var_export($e,true).', got '.var_export($a,true));}
    public function true(mixed $a,string $m=''):void{$this->same(true,$a,$m);}
    public function finish():int{echo "\n{$this->p} passed, {$this->f} failed\n";return $this->f?1:0;}
}
function brpc(mixed $result,int $status=200):HttpResponse{return new HttpResponse($status,json_encode(['result'=>$result,'error'=>null,'id'=>'cpc'],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));}
function berror(int $code,string $message):HttpResponse{return new HttpResponse(200,json_encode(['result'=>null,'error'=>['code'=>$code,'message'=>$message],'id'=>'cpc'],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));}
function btxid(string $c='a'):string{return str_repeat($c,64);}
function bqueue(BitcoinQueueHttp $h,string $receiver,float $v1=0.05,float $v2=0.075,int $confirmations=3,string $chain='main'):void{
    $block=btxid('b');
    $h->queue[]=brpc(['chain'=>$chain,'blocks'=>900000]);
    $h->queue[]=brpc([
      'txid'=>btxid(),'blockhash'=>$block,'confirmations'=>$confirmations,'blocktime'=>1791162000,
      'vout'=>[
        ['value'=>$v1,'n'=>0,'scriptPubKey'=>['address'=>$receiver]],
        ['value'=>$v2,'n'=>1,'scriptPubKey'=>['address'=>$receiver]],
      ],
    ]);
    $h->queue[]=brpc(['hash'=>$block,'height'=>899998,'confirmations'=>$confirmations,'time'=>1791162000]);
}

$s=new BitcoinSuite();
$s->run('Bitcoin transaction reference canonicalizes hexadecimal txid',function($t){
    $t->same(str_repeat('a',64),TransactionReference::normalize(strtoupper(str_repeat('a',64))));
});
$s->run('Bitcoin amount conversion preserves satoshi precision',function($t){
    $t->same('12345678',BitcoinAmount::toSatoshis('0.12345678'));
    $t->same('1',BitcoinAmount::toSatoshis('0.00000001'));
    $t->same('100000000',BitcoinAmount::toSatoshis(1));
});
$s->run('Bitcoin address codec validates Base58Check network',function($t){
    $address='1BoatSLRHtKNngkdXEeobR76b53LETtpyT';
    $t->same($address,AddressCodec::normalize($address,'mainnet'));
    $t->same('',AddressCodec::normalize($address,'testnet'));
});
$s->run('Bitcoin verifier aggregates multiple outputs to receiver',function($t){
    $h=new BitcoinQueueHttp();$receiver='1BoatSLRHtKNngkdXEeobR76b53LETtpyT';bqueue($h,$receiver);
    $v=new BitcoinUtxoVerifier($h,new BitcoinNetworkConfig('https://btc.example','main','mainnet',2));
    $r=$v->verify(new VerificationRequest(btxid(),$receiver,'12500000'))->toArray();
    $t->same(true,$r['ok']);$t->same('12500000',$r['amount_raw']);$t->same(3,$r['confirmations']);
});
$s->run('Bitcoin verifier rejects wrong receiver and underpayment',function($t){
    $receiver='1BoatSLRHtKNngkdXEeobR76b53LETtpyT';
    $other='1KFHE7w8BhaENAswwryaoccDb6qcT6DbYY';
    $h=new BitcoinQueueHttp();bqueue($h,$other);
    $v=new BitcoinUtxoVerifier($h,new BitcoinNetworkConfig('https://btc.example','main','mainnet',2));
    $r=$v->verify(new VerificationRequest(btxid(),$receiver,'1'))->toArray();$t->same('receiver_mismatch',$r['code']);

    $h2=new BitcoinQueueHttp();bqueue($h2,$receiver,0.00000001,0.0);
    $r2=(new BitcoinUtxoVerifier($h2,new BitcoinNetworkConfig('https://btc.example','main','mainnet',2)))
      ->verify(new VerificationRequest(btxid(),$receiver,'2'))->toArray();
    $t->same('amount_too_low',$r2['code']);
});
$s->run('Bitcoin verifier waits for configured confirmations',function($t){
    $h=new BitcoinQueueHttp();$receiver='1BoatSLRHtKNngkdXEeobR76b53LETtpyT';bqueue($h,$receiver,0.05,0.075,1);
    $v=new BitcoinUtxoVerifier($h,new BitcoinNetworkConfig('https://btc.example','main','mainnet',2));
    $r=$v->verify(new VerificationRequest(btxid(),$receiver,'1'))->toArray();
    $t->same('insufficient_confirmations',$r['code']);$t->same(1,$r['confirmations']);
});
$s->run('Bitcoin wrong-network provider fails over without settling from wrong chain',function($t){
    $h=new BitcoinQueueHttp();$receiver='1BoatSLRHtKNngkdXEeobR76b53LETtpyT';
    $h->queue[]=brpc(['chain'=>'test','blocks'=>1]);
    bqueue($h,$receiver);
    $v=new BitcoinUtxoVerifier($h,new BitcoinNetworkConfig(
      ['https://btc-wrong.example','https://btc-good.example'],'main','mainnet',2
    ));
    $r=$v->verify(new VerificationRequest(btxid(),$receiver,'1'))->toArray();
    $t->same(true,$r['ok']);$t->same(1,$r['provider_index']);$t->same(2,$r['provider_attempts']);
});
$s->run('Bitcoin RPC basic auth stays in provider headers',function($t){
    $h=new BitcoinQueueHttp();$receiver='1BoatSLRHtKNngkdXEeobR76b53LETtpyT';bqueue($h,$receiver);
    $v=new BitcoinUtxoVerifier($h,new BitcoinNetworkConfig([
      ['url'=>'https://btc.example','username'=>'rpcuser','password'=>'rpcpass']
    ],'main','mainnet',2));
    $r=$v->verify(new VerificationRequest(btxid(),$receiver,'1'))->toArray();
    $t->same(true,$r['ok']);
    $t->same('Basic '.base64_encode('rpcuser:rpcpass'),$h->calls[0]['headers']['Authorization']);
});
$s->run('runtime registry exposes Bitcoin UTXO asset',function($t){
    $btc=[[
      'chain'=>'BITCOIN','network'=>'mainnet','asset'=>'BTC','decimals'=>8,'kind'=>'native',
      'rpc_url'=>'https://btc.example','rpc_chain'=>'main','confirmations'=>2,
    ]];
    $cfg=new RuntimeConfig('/tmp/x.sqlite','/tmp/l','0123456789abcdef0123456789abcdef',false,'https://api.trongrid.io','','TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t','','',10,[],[],$btc);
    $assets=new ConfiguredAssetRegistry($cfg);
    $t->same('BITCOIN',$assets->find('BITCOIN','BTC')->chainFamily());
    $t->same('UTXO',$assets->find('BITCOIN','BTC')->protocol());
    $registry=new ConfiguredVerifierRegistry(new BitcoinQueueHttp(),$cfg);
    $t->true($registry->forAsset('BITCOIN','BTC') instanceof BitcoinUtxoVerifier);
});

exit($s->finish());
