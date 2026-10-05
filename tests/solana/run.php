<?php
require_once dirname(__DIR__, 2) . '/runtime/autoload.php';

use CryptoPaymentCore\Chain\VerificationRequest;
use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Http\HttpClientException;
use CryptoPaymentCore\Http\HttpResponse;
use CryptoPaymentCore\Solana\AddressCodec;
use CryptoPaymentCore\Solana\SolanaNativeVerifier;
use CryptoPaymentCore\Solana\SolanaNetworkConfig;
use CryptoPaymentCore\Solana\SolanaSplVerifier;
use CryptoPaymentCore\Solana\TransactionReference;
use CryptoPaymentCore\Support\Base58;
use CryptoPaymentRuntime\Asset\ConfiguredAssetRegistry;
use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Verifier\ConfiguredVerifierRegistry;

final class SolanaQueueHttp implements HttpClient {
    public array $queue=array();
    public array $calls=array();
    public function get(string $url,array $headers=array(),int $timeoutSeconds=20):HttpResponse { throw new HttpClientException('GET not expected.'); }
    public function postJson(string $url,array $payload,array $headers=array(),int $timeoutSeconds=20):HttpResponse {
        $this->calls[]=array('url'=>$url,'payload'=>$payload);
        if(!$this->queue) throw new HttpClientException('No response queued.');
        $next=array_shift($this->queue);
        if($next instanceof Throwable) throw $next;
        return $next;
    }
}
final class SolanaSuite {
    private int $p=0,$f=0;
    public function run(string $n,callable $fn):void{try{$fn($this);$this->p++;echo "PASS  $n\n";}catch(Throwable $e){$this->f++;echo "FAIL  $n\n      {$e->getMessage()}\n";}}
    public function same(mixed $e,mixed $a,string $m=''):void{if($e!==$a)throw new RuntimeException(($m?$m.' — ':'').'expected '.var_export($e,true).', got '.var_export($a,true));}
    public function true(mixed $a,string $m=''):void{$this->same(true,$a,$m);}
    public function finish():int{echo "\n{$this->p} passed, {$this->f} failed\n";return $this->f?1:0;}
}
function srpc(mixed $result,int $status=200):HttpResponse{return new HttpResponse($status,json_encode(['jsonrpc'=>'2.0','id'=>1,'result'=>$result],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));}
function saddr(int $byte):string{return Base58::encode(str_repeat(chr($byte),32));}
function ssig(int $byte=0x33):string{return Base58::encode(str_repeat(chr($byte),64));}
function nativeTx(string $signature,string $source,string $receiver,string $lamports='1000000000',string $status='finalized'):array{
    return [
      srpc(saddr(0x66)),
      srpc(['context'=>['slot'=>1234],'value'=>[[
        'slot'=>1234,'confirmations'=>null,'err'=>null,'confirmationStatus'=>$status,
      ]]]),
      srpc([
        'slot'=>1234,'blockTime'=>1791162000,
        'meta'=>['err'=>null,'innerInstructions'=>[]],
        'transaction'=>[
          'signatures'=>[$signature],
          'message'=>[
            'accountKeys'=>[$source,$receiver],
            'instructions'=>[[
              'program'=>'system',
              'programId'=>'11111111111111111111111111111111',
              'parsed'=>['type'=>'transfer','info'=>[
                'source'=>$source,'destination'=>$receiver,'lamports'=>$lamports,
              ]],
            ]],
          ],
        ],
      ]),
    ];
}
function splTx(string $signature,string $receiver,string $mint,string $before='1000000',string $after='13500000',string $status='finalized'):array{
    return [
      srpc(saddr(0x66)),
      srpc(['context'=>['slot'=>1234],'value'=>[[
        'slot'=>1234,'confirmations'=>null,'err'=>null,'confirmationStatus'=>$status,
      ]]]),
      srpc([
        'slot'=>1234,'blockTime'=>1791162000,
        'meta'=>[
          'err'=>null,'innerInstructions'=>[],
          'preTokenBalances'=>[[
            'accountIndex'=>2,'mint'=>$mint,'owner'=>$receiver,
            'uiTokenAmount'=>['amount'=>$before,'decimals'=>6],
          ]],
          'postTokenBalances'=>[[
            'accountIndex'=>2,'mint'=>$mint,'owner'=>$receiver,
            'uiTokenAmount'=>['amount'=>$after,'decimals'=>6],
          ]],
        ],
        'transaction'=>[
          'signatures'=>[$signature],
          'message'=>['accountKeys'=>[saddr(0x11),$receiver,saddr(0x55)],'instructions'=>[]],
        ],
      ]),
    ];
}
function enqueue(SolanaQueueHttp $h,array $responses):void{foreach($responses as $r)$h->queue[]=$r;}

$s=new SolanaSuite();
$s->run('Base58 codec preserves Solana address and signature bytes',function($t){
    $address=saddr(0x22);$signature=ssig();
    $t->same(32,strlen(Base58::decode($address)));
    $t->same(64,strlen(Base58::decode($signature)));
    $t->same($address,AddressCodec::normalize($address));
    $t->same($signature,TransactionReference::normalize($signature));
});
$s->run('Solana transaction reference remains case-sensitive and unmodified',function($t){
    $signature=ssig(0x7f);
    $t->same($signature,TransactionReference::normalize($signature));
    $t->true($signature!==strtolower($signature));
});
$s->run('SOL native verifier confirms finalized system transfer',function($t){
    $h=new SolanaQueueHttp();$sig=ssig();$receiver=saddr(0x22);$source=saddr(0x11);
    enqueue($h,nativeTx($sig,$source,$receiver));
    $v=new SolanaNativeVerifier($h,new SolanaNetworkConfig('https://sol.example',saddr(0x66),'finalized'));
    $r=$v->verify(new VerificationRequest($sig,$receiver,'1000000000'))->toArray();
    $t->same(true,$r['ok']);$t->same('1000000000',$r['amount_raw']);$t->same('finalized',$r['confirmation_status']);
});
$s->run('SOL verifier rejects wrong receiver and underpayment',function($t){
    $sig=ssig();$receiver=saddr(0x22);$source=saddr(0x11);
    $h=new SolanaQueueHttp();enqueue($h,nativeTx($sig,$source,saddr(0x23)));
    $v=new SolanaNativeVerifier($h,new SolanaNetworkConfig('https://sol.example',saddr(0x66),'finalized'));
    $r=$v->verify(new VerificationRequest($sig,$receiver,'1'))->toArray();$t->same('receiver_mismatch',$r['code']);

    $h2=new SolanaQueueHttp();enqueue($h2,nativeTx($sig,$source,$receiver,'1'));
    $r2=(new SolanaNativeVerifier($h2,new SolanaNetworkConfig('https://sol.example',saddr(0x66),'finalized')))
      ->verify(new VerificationRequest($sig,$receiver,'2'))->toArray();
    $t->same('amount_too_low',$r2['code']);
});
$s->run('Solana finalized policy waits on confirmed-only signature',function($t){
    $h=new SolanaQueueHttp();$sig=ssig();$receiver=saddr(0x22);
    $h->queue[]=srpc(saddr(0x66));
    $h->queue[]=srpc(['context'=>['slot'=>1234],'value'=>[[
      'slot'=>1234,'confirmations'=>1,'err'=>null,'confirmationStatus'=>'confirmed',
    ]]]);
    $v=new SolanaNativeVerifier($h,new SolanaNetworkConfig('https://sol.example',saddr(0x66),'finalized'));
    $r=$v->verify(new VerificationRequest($sig,$receiver,'1'))->toArray();
    $t->same('insufficient_finality',$r['code']);
});
$s->run('Solana provider genesis mismatch fails over to correct network',function($t){
    $h=new SolanaQueueHttp();$sig=ssig();$receiver=saddr(0x22);$source=saddr(0x11);
    $h->queue[]=srpc(saddr(0x67));
    enqueue($h,nativeTx($sig,$source,$receiver));
    $v=new SolanaNativeVerifier($h,new SolanaNetworkConfig(
      ['https://sol-wrong.example','https://sol-good.example'],saddr(0x66),'finalized'
    ));
    $r=$v->verify(new VerificationRequest($sig,$receiver,'1'))->toArray();
    $t->same(true,$r['ok']);$t->same(1,$r['provider_index']);$t->same(2,$r['provider_attempts']);
});
$s->run('SPL verifier confirms receiver token-balance increase for configured mint',function($t){
    $h=new SolanaQueueHttp();$sig=ssig();$receiver=saddr(0x22);$mint=saddr(0x44);
    enqueue($h,splTx($sig,$receiver,$mint));
    $v=new SolanaSplVerifier($h,new SolanaNetworkConfig('https://sol.example',saddr(0x66),'finalized',$mint));
    $r=$v->verify(new VerificationRequest($sig,$receiver,'12500000'))->toArray();
    $t->same(true,$r['ok']);$t->same('12500000',$r['amount_raw']);
});
$s->run('SPL verifier rejects wrong mint and insufficient token delta',function($t){
    $sig=ssig();$receiver=saddr(0x22);$mint=saddr(0x44);
    $h=new SolanaQueueHttp();enqueue($h,splTx($sig,$receiver,saddr(0x45)));
    $v=new SolanaSplVerifier($h,new SolanaNetworkConfig('https://sol.example',saddr(0x66),'finalized',$mint));
    $r=$v->verify(new VerificationRequest($sig,$receiver,'1'))->toArray();$t->same('wrong_token',$r['code']);

    $h2=new SolanaQueueHttp();enqueue($h2,splTx($sig,$receiver,$mint,'100','101'));
    $r2=(new SolanaSplVerifier($h2,new SolanaNetworkConfig('https://sol.example',saddr(0x66),'finalized',$mint)))
      ->verify(new VerificationRequest($sig,$receiver,'2'))->toArray();
    $t->same('amount_too_low',$r2['code']);
});
$s->run('runtime registry exposes SOL native and SPL assets',function($t){
    $sol=[
      [
        'chain'=>'SOLANA','network'=>'mainnet-beta','asset'=>'SOL','kind'=>'native','decimals'=>9,
        'rpc_urls'=>['https://sol-a.example','https://sol-b.example'],'genesis_hash'=>saddr(0x66),'commitment'=>'finalized',
      ],
      [
        'chain'=>'SOLANA','network'=>'mainnet-beta','asset'=>'USDC','kind'=>'token','decimals'=>6,
        'mint'=>saddr(0x44),'rpc_url'=>'https://sol.example','genesis_hash'=>saddr(0x66),'commitment'=>'finalized',
      ],
    ];
    $cfg=new RuntimeConfig('/tmp/x.sqlite','/tmp/l','0123456789abcdef0123456789abcdef',false,'https://api.trongrid.io','','TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t','','',10,[],$sol);
    $assets=new ConfiguredAssetRegistry($cfg);
    $t->same('SOLANA',$assets->find('SOLANA','SOL')->chainFamily());
    $t->same('SPL',$assets->find('SOLANA','USDC')->protocol());
    $registry=new ConfiguredVerifierRegistry(new SolanaQueueHttp(),$cfg);
    $t->true($registry->forAsset('SOLANA','SOL') instanceof SolanaNativeVerifier);
    $t->true($registry->forAsset('SOLANA','USDC') instanceof SolanaSplVerifier);
});

exit($s->finish());
