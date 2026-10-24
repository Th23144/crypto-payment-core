<?php
require_once dirname(__DIR__,2).'/core/autoload.php';

use CryptoPaymentCore\Chain\IncomingTransferCandidate;
use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Http\HttpClientException;
use CryptoPaymentCore\Http\HttpResponse;
use CryptoPaymentCore\Tron\TronNetworkConfig;
use CryptoPaymentCore\Tron\TronSolidifiedReceiptInspector;

final class SolidityMockHttp implements HttpClient {
    public array $queue=array(),$calls=array();
    public function get(string $url,array $headers=array(),int $timeoutSeconds=20):HttpResponse {
        throw new RuntimeException('Solidified proof must never use unsolidified GET.');
    }
    public function postJson(string $url,array $payload,array $headers=array(),int $timeoutSeconds=20):HttpResponse {
        $this->calls[]=array('url'=>$url,'payload'=>$payload);
        if(!$this->queue)throw new RuntimeException('Mock API response queue exhausted');
        $next=array_shift($this->queue);
        if($next instanceof Throwable)throw $next;
        return $next;
    }
}
final class SolidityTests {
    private int $passes=0,$failures=0;
    public function run(string $label,callable $test):void {
        try{$test($this);$this->passes++;echo "PASS  $label\n";}
        catch(Throwable $e){$this->failures++;echo "FAIL  $label: ".$e->getMessage()."\n";}
    }
    public function same($a,$b):void {
        if($a!==$b)throw new RuntimeException('expected '.var_export($a,true).', got '.var_export($b,true));
    }
    public function end():int {echo "{$this->passes} passed, {$this->failures} failed\n";return $this->failures?1:0;}
}
function solidityCandidate(array $options=array()):IncomingTransferCandidate {
    $x=array_replace(array(
        'hash'=>str_repeat('a',64),'from'=>'411111111111111111111111111111111111111111',
        'to'=>'412222222222222222222222222222222222222222',
        'contract'=>'41a614f803b6fd780986a42c78ec9c7f77e6ded13c',
        'amount'=>'12500000','ms'=>strtotime('2026-09-20 00:10:00 UTC')*1000,'chain'=>'TRON'
    ),$options);
    return new IncomingTransferCandidate($x['chain'],'USDT',$x['hash'],$x['from'],$x['to'],$x['contract'],$x['amount'],$x['ms']);
}
function solidifiedLog(array $changes=array()):array {
    return array_replace(array(
        'address'=>'a614f803b6fd780986a42c78ec9c7f77e6ded13c',
        'topics'=>array(
            'ddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef',
            str_repeat('0',24).str_repeat('1',40),
            str_repeat('0',24).str_repeat('2',40)
        ),
        'data'=>str_pad('bebc20',64,'0',STR_PAD_LEFT)
    ),$changes);
}
function solidifiedBody(array $changes=array()):array {
    return array_replace(array(
        'txID'=>str_repeat('a',64),
        'raw_data'=>array('contract'=>array(array('type'=>'TriggerSmartContract'))),
        'ret'=>array(array('contractRet'=>'SUCCESS'))
    ),$changes);
}
function solidifiedInfo(array $changes=array()):array {
    return array_replace(array(
        'id'=>str_repeat('a',64),
        'blockNumber'=>1234567,
        'blockTimeStamp'=>strtotime('2026-09-20 00:10:00 UTC')*1000,
        'receipt'=>array('result'=>'SUCCESS'),
        'log'=>array(solidifiedLog())
    ),$changes);
}
function mockResponse(array $payload,int $http=200):HttpResponse {
    return new HttpResponse($http,json_encode($payload,JSON_THROW_ON_ERROR));
}
function runSolidified(SolidityMockHttp $http,?array $body=null,?array $info=null,?IncomingTransferCandidate $candidate=null):array {
    $http->queue[]=mockResponse($body??solidifiedBody());
    $http->queue[]=mockResponse($info??solidifiedInfo());
    return (new TronSolidifiedReceiptInspector(
        $http,new TronNetworkConfig('https://api.trongrid.io','TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t')
    ))->inspect($candidate??solidityCandidate());
}
$t=new SolidityTests();
$t->run('only a success receipt from SolidityNode with exact one Transfer can pass the read-only gate',function($t) {
    $http=new SolidityMockHttp();$r=runSolidified($http);
    $t->same('solidified_review_only',$r['status']);
    $t->same(1234567,$r['block_number']);
    $t->same(2,count($http->calls));
    $t->same('https://api.trongrid.io/walletsolidity/gettransactionbyid',$http->calls[0]['url']);
    $t->same('https://api.trongrid.io/walletsolidity/gettransactioninfobyid',$http->calls[1]['url']);
    $t->same(array('value'=>str_repeat('a',64)),$http->calls[0]['payload']);
});
foreach(array(
    'two valid Transfer logs'=>solidifiedInfo(array('log'=>array(solidifiedLog(),solidifiedLog()))),
    'extra transfer to another receiver'=>solidifiedInfo(array('log'=>array(solidifiedLog(),
        solidifiedLog(array('topics'=>array(
            'ddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef',
            str_repeat('0',24).str_repeat('3',40),str_repeat('0',24).str_repeat('4',40)
        )))))),
    'wrong transfer contract'=>solidifiedInfo(array('log'=>array(solidifiedLog(array('address'=>'413333333333333333333333333333333333333333'))))),
    'wrong raw amount'=>solidifiedInfo(array('log'=>array(solidifiedLog(array('data'=>str_pad('bdb020',64,'0',STR_PAD_LEFT)))))),
    'receipt reverted'=>solidifiedInfo(array('receipt'=>array('result'=>'REVERT'))),
    'receipt top-level FAILED'=>solidifiedInfo(array('result'=>'FAILED')),
    'receipt block time drift'=>solidifiedInfo(array('blockTimeStamp'=>strtotime('2026-09-20 00:10:01 UTC')*1000)),
    'receipt mismatched id'=>solidifiedInfo(array('id'=>str_repeat('b',64))),
    'malformed indexed transfer topics'=>solidifiedInfo(array('log'=>array(solidifiedLog(array('topics'=>array('ddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef')))))),
    'receipt has no logs'=>solidifiedInfo(array('log'=>array())),
    'invalid indexed address padding'=>solidifiedInfo(array('log'=>array(solidifiedLog(array('topics'=>array(
        'ddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef',
        str_repeat('f',24).str_repeat('1',40),
        str_repeat('0',24).str_repeat('2',40)
    ))))))
) as $label=>$bad) {
    $t->run($label.' cannot pass solidified gate',function($t) use($bad) {
        $http=new SolidityMockHttp();$r=runSolidified($http,null,$bad);
        $t->same('manual_review',$r['status']);
    });
}
$t->run('non-TriggerSmartContract body is not a TRC20 proof',function($t) {
    $http=new SolidityMockHttp();$r=runSolidified($http,solidifiedBody(array(
        'raw_data'=>array('contract'=>array(array('type'=>'TransferContract')))
    )));
    $t->same('manual_review',$r['status']);
    $t->same(1,count($http->calls));
});
$t->run('solidified body txid must match exact queried transaction hash',function($t) {
    $http=new SolidityMockHttp();$r=runSolidified($http,solidifiedBody(array('txID'=>str_repeat('b',64))));
    $t->same('manual_review',$r['status']);
    $t->same(1,count($http->calls));
});
$t->run('body not yet solidified requires retry instead of treating transaction as failed',function($t) {
    $http=new SolidityMockHttp();$r=runSolidified($http,array());
    $t->same('retryable',$r['status']);
});
$t->run('receipt not yet visible in solidified node requires retry',function($t) {
    $http=new SolidityMockHttp();$r=runSolidified($http,null,array());
    $t->same('retryable',$r['status']);
});
$t->run('HTTP 429 from solidified state is retryable',function($t) {
    $http=new SolidityMockHttp();$http->queue[]=mockResponse(array(),429);
    $r=(new TronSolidifiedReceiptInspector(
        $http,new TronNetworkConfig('https://api.trongrid.io','TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t')
    ))->inspect(solidityCandidate());
    $t->same('retryable',$r['status']);
});
$t->run('mismatched chain and contract are stopped before provider requests',function($t) {
    $http=new SolidityMockHttp();
    $inspector=new TronSolidifiedReceiptInspector(
        $http,new TronNetworkConfig('https://api.trongrid.io','TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t')
    );
    $t->same('manual_review',$inspector->inspect(solidityCandidate(array('chain'=>'TRON_NILE')))['status']);
    $t->same('manual_review',$inspector->inspect(solidityCandidate(array('contract'=>'413333333333333333333333333333333333333333')))['status']);
    $t->same(0,count($http->calls));
});
$t->run('non-Transfer log is permitted if exactly one Transfer is matched',function($t) {
    $http=new SolidityMockHttp();
    $extra=array('topics'=>array(str_repeat('b',64)),'address'=>'a614f803b6fd780986a42c78ec9c7f77e6ded13c','data'=>'');
    $r=runSolidified($http,null,solidifiedInfo(array('log'=>array($extra,solidifiedLog()))));
    $t->same('solidified_review_only',$r['status']);
});
exit($t->end());
