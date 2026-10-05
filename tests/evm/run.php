<?php
require_once dirname(__DIR__, 2) . '/runtime/autoload.php';

use CryptoPaymentCore\Chain\VerificationRequest;
use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Evm\AddressCodec;
use CryptoPaymentCore\Evm\EvmErc20Verifier;
use CryptoPaymentCore\Evm\EvmNetworkConfig;
use CryptoPaymentCore\Evm\TransactionReference;
use CryptoPaymentCore\Http\HttpClientException;
use CryptoPaymentCore\Http\HttpResponse;
use CryptoPaymentCore\Support\DecimalInteger;
use CryptoPaymentRuntime\Asset\ConfiguredAssetRegistry;
use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Verifier\ConfiguredVerifierRegistry;

final class EvmQueueHttp implements HttpClient {
    public array $queue = array();
    public array $calls = array();
    public function get(string $url, array $headers = array(), int $timeoutSeconds = 20): HttpResponse {
        throw new HttpClientException('GET not expected.');
    }
    public function postJson(string $url, array $payload, array $headers = array(), int $timeoutSeconds = 20): HttpResponse {
        $this->calls[] = $payload;
        if (!$this->queue) throw new HttpClientException('No response queued.');
        $next = array_shift($this->queue);
        if ($next instanceof Throwable) throw $next;
        return $next;
    }
}
final class EvmSuite {
    private int $p=0,$f=0;
    public function run(string $n, callable $fn):void{try{$fn($this);$this->p++;echo "PASS  $n\n";}catch(Throwable $e){$this->f++;echo "FAIL  $n\n      {$e->getMessage()}\n";}}
    public function same(mixed $e,mixed $a,string $m=''):void{if($e!==$a)throw new RuntimeException(($m?$m.' — ':'').'expected '.var_export($e,true).', got '.var_export($a,true));}
    public function true(mixed $a,string $m=''):void{$this->same(true,$a,$m);}
    public function finish():int{echo "\n{$this->p} passed, {$this->f} failed\n";return $this->f?1:0;}
}
function rpc(mixed $result,int $status=200):HttpResponse{return new HttpResponse($status,json_encode(['jsonrpc'=>'2.0','id'=>1,'result'=>$result],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));}
function transferLog(string $to='2222222222222222222222222222222222222222',string $contract='aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',string $amount='bebc20'):array{
    return [
        'address'=>'0x'.$contract,
        'topics'=>[
            '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef',
            '0x'.str_repeat('0',24).'1111111111111111111111111111111111111111',
            '0x'.str_repeat('0',24).$to,
        ],
        'data'=>'0x'.str_pad($amount,64,'0',STR_PAD_LEFT),
    ];
}
function evmVerifier(EvmQueueHttp $http,int $confirmations=12):EvmErc20Verifier{
    return new EvmErc20Verifier($http,new EvmNetworkConfig('https://rpc.example',1,'0xaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',$confirmations));
}
function evmRequest(?string $created=null):VerificationRequest{
    return new VerificationRequest('0x'.str_repeat('b',64),'0x2222222222222222222222222222222222222222','12500000',$created);
}
function queueSuccess(EvmQueueHttp $http,array $logs=null,int $latest=111,int $block=100,int $timestamp=1791162000):void{
    $logs ??= [transferLog()];
    $http->queue[] = rpc('0x1');
    $http->queue[] = rpc(['status'=>'0x1','blockNumber'=>'0x'.dechex($block),'logs'=>$logs]);
    $http->queue[] = rpc('0x'.dechex($latest));
    $http->queue[] = rpc(['timestamp'=>'0x'.dechex($timestamp)]);
}

$s=new EvmSuite();
$s->run('EVM address and transaction codecs canonicalize without destroying identity',function($t){
    $t->same('0xaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',AddressCodec::normalize('0xAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'));
    $t->same('0x'.str_repeat('b',64),TransactionReference::normalize(strtoupper(str_repeat('b',64))));
});
$s->run('decimal integer helper can aggregate token transfers beyond native integer size',function($t){
    $t->same('1000000000000000000000000000000',DecimalInteger::add('999999999999999999999999999999','1'));
});
$s->run('generic ERC20 verifier confirms configured token and finality',function($t){
    $h=new EvmQueueHttp();queueSuccess($h);
    $r=evmVerifier($h)->verify(evmRequest())->toArray();
    $t->same(true,$r['ok']);$t->same('12500000',$r['amount_raw']);$t->same(12,$r['confirmations']);
});
$s->run('ERC20 verifier aggregates multiple transfers to the receiver',function($t){
    $h=new EvmQueueHttp();
    queueSuccess($h,[transferLog(amount:'5f5e10'),transferLog(amount:'5f5e10')]);
    $r=evmVerifier($h)->verify(new VerificationRequest('0x'.str_repeat('b',64),'0x2222222222222222222222222222222222222222','12000000'))->toArray();
    $t->same(true,$r['ok']);$t->same('12500000',$r['amount_raw']);
});
$s->run('ERC20 verifier waits for configured confirmations',function($t){
    $h=new EvmQueueHttp();queueSuccess($h,latest:104);
    $r=evmVerifier($h,12)->verify(evmRequest())->toArray();
    $t->same('insufficient_confirmations',$r['code']);$t->same(5,$r['confirmations']);
});
$s->run('ERC20 verifier rejects provider connected to the wrong chain',function($t){
    $h=new EvmQueueHttp();$h->queue[] = rpc('0xa4b1');
    $r=evmVerifier($h)->verify(evmRequest())->toArray();
    $t->same('provider_chain_mismatch',$r['code']);
});
$s->run('ERC20 verifier rejects wrong receiver and wrong token deterministically',function($t){
    $h=new EvmQueueHttp();queueSuccess($h,[transferLog(to:'3333333333333333333333333333333333333333')]);
    $r=evmVerifier($h)->verify(evmRequest())->toArray();$t->same('receiver_mismatch',$r['code']);
    $h2=new EvmQueueHttp();queueSuccess($h2,[transferLog(contract:'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb')]);
    $r2=evmVerifier($h2)->verify(evmRequest())->toArray();$t->same('wrong_token',$r2['code']);
});
$s->run('configured runtime registry can expose more than one chain without code duplication',function($t){
    $evm=[[
        'chain'=>'ETHEREUM','network'=>'mainnet','asset'=>'USDT','decimals'=>6,
        'contract'=>'0xaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
        'rpc_url'=>'https://rpc.example','chain_id'=>1,'confirmations'=>12,
    ]];
    $cfg=new RuntimeConfig('/tmp/x.sqlite','/tmp/l','0123456789abcdef0123456789abcdef',false,'https://api.trongrid.io','','TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t','','',10,$evm);
    $assets=new ConfiguredAssetRegistry($cfg);
    $t->same(2,count($assets->all()));
    $t->same('EVM',$assets->find('ETHEREUM','USDT')->chainFamily());
    $http=new EvmQueueHttp();
    $verifiers=new ConfiguredVerifierRegistry($http,$cfg);
    $t->true($verifiers->forAsset('ETHEREUM','USDT') instanceof EvmErc20Verifier);
});

exit($s->finish());
