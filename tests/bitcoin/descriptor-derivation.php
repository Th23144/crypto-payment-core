<?php
require_once dirname(__DIR__,2).'/runtime/autoload.php';

use CryptoPaymentCore\Contracts\Clock;
use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Contracts\LockManager;
use CryptoPaymentCore\Http\HttpResponse;
use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\ReceivingAddress\BitcoinDescriptorReplenisher;
use CryptoPaymentRuntime\ReceivingAddress\ConfiguredBitcoinDescriptorSourceRegistry;
use CryptoPaymentRuntime\ReceivingAddress\ReceivingAddressDerivationException;
use CryptoPaymentRuntime\ReceivingAddress\ReceivingAddressDerivationStore;
use CryptoPaymentRuntime\ReceivingAddress\ReceivingAddressStore;

final class DescriptorHttp implements HttpClient {
    public array $queue=[];public array $calls=[];
    public function get(string $url,array $headers=[],int $timeoutSeconds=20):HttpResponse{throw new RuntimeException('GET not expected.');}
    public function postJson(string $url,array $payload,array $headers=[],int $timeoutSeconds=20):HttpResponse{
        $this->calls[]=['url'=>$url,'payload'=>$payload,'headers'=>$headers];
        if(!$this->queue)throw new RuntimeException('No descriptor RPC fixture queued.');
        return array_shift($this->queue);
    }
}
final class DescriptorClock implements Clock {
    public function now():DateTimeImmutable{return new DateTimeImmutable('2026-10-06T10:30:00+00:00');}
}
final class DescriptorLocks implements LockManager {
    public function synchronized(string $scope,callable $callback){return $callback();}
}
final class MemDerivationState implements ReceivingAddressDerivationStore {
    public array $rows=[];
    private function key(string $c,string $a,string $n):string{return strtoupper($c).':'.strtoupper($a).':'.$n;}
    public function state(string $c,string $a,string $n):?array{return $this->rows[$this->key($c,$a,$n)]??null;}
    public function initialize(string $c,string $a,string $n,string $f,DateTimeImmutable $now):array{
        $k=$this->key($c,$a,$n);
        if(!isset($this->rows[$k]))$this->rows[$k]=[
            'chain'=>strtoupper($c),'asset'=>strtoupper($a),'network'=>$n,
            'descriptor_fingerprint'=>$f,'next_index'=>0,
            'created_at'=>$now->format(DATE_ATOM),'updated_at'=>$now->format(DATE_ATOM),
        ];
        return $this->rows[$k];
    }
    public function advance(string $c,string $a,string $n,string $f,int $expected,int $next,DateTimeImmutable $now):bool{
        $k=$this->key($c,$a,$n);$row=$this->rows[$k]??null;
        if($row===null||$row['descriptor_fingerprint']!==$f||$row['next_index']!==$expected)return false;
        $row['next_index']=$next;$row['updated_at']=$now->format(DATE_ATOM);$this->rows[$k]=$row;return true;
    }
}
final class MemDerivedAddresses implements ReceivingAddressStore {
    public array $rows=[];private int $seq=0;
    public function register(string $c,string $a,string $n,string $address,?string $label,DateTimeImmutable $now):array{
        foreach($this->rows as $row)if($row['chain']===strtoupper($c)&&$row['asset']===strtoupper($a)&&$row['address']===$address)return $row;
        $id='addr_'.(++$this->seq);
        return $this->rows[$id]=['id'=>$id,'chain'=>strtoupper($c),'asset'=>strtoupper($a),'network'=>$n,'address'=>$address,'label'=>$label,'status'=>'available','assigned_payment_id'=>null,'created_at'=>$now->format(DATE_ATOM),'assigned_at'=>null,'retired_at'=>null];
    }
    public function reserve(string $c,string $a,string $n,string $paymentId,DateTimeImmutable $now):?array{return null;}
    public function findByPaymentId(string $paymentId):?array{return null;}
    public function registerMany(string $c,string $a,string $n,array $entries,DateTimeImmutable $now):array{
        $created=0;$existing=0;$rows=[];
        foreach($entries as $entry){$before=count($this->rows);$row=$this->register($c,$a,$n,$entry['address'],$entry['label']??null,$now);if(count($this->rows)>$before)$created++;else$existing++;$rows[]=$row;}
        return ['created'=>$created,'existing'=>$existing,'rows'=>$rows];
    }
    public function counts(string $c,string $a,?string $n=null):array{
        $out=['available'=>0,'assigned'=>0,'retired'=>0,'total'=>0];
        foreach($this->rows as $row)if($row['chain']===strtoupper($c)&&$row['asset']===strtoupper($a)&&($n===null||$row['network']===$n)){$out['total']++;$out[$row['status']]++;}
        return $out;
    }
    public function summaries():array{return [];}
    public function all(int $limit=500):array{return array_slice(array_values($this->rows),0,$limit);}
    public function retire(string $addressId,DateTimeImmutable $now):bool{return false;}
}
final class DescriptorSuite {
    private int $p=0,$f=0;
    public function run(string $n,callable $fn):void{try{$fn($this);$this->p++;echo "PASS  $n\n";}catch(Throwable $e){$this->f++;echo "FAIL  $n\n      {$e->getMessage()}\n";}}
    public function same(mixed $e,mixed $a):void{if($e!==$a)throw new RuntimeException('expected '.var_export($e,true).', got '.var_export($a,true));}
    public function true(bool $v):void{$this->same(true,$v);}
    public function finish():int{echo "\n{$this->p} passed, {$this->f} failed\n";return $this->f?1:0;}
}

function rpcResult(mixed $result):HttpResponse{
    return new HttpResponse(200,json_encode(['result'=>$result,'error'=>null,'id'=>'crypto-payment-core'],JSON_THROW_ON_ERROR));
}
function descriptorConfig(string $descriptor='wpkh([73c5da0a/84h/0h/0h]xpub-example/0/*)'):RuntimeConfig{
    $bitcoin=[[
        'chain'=>'BITCOIN','network'=>'mainnet','asset'=>'BTC','kind'=>'native','decimals'=>8,
        'providers'=>[['url'=>'https://bitcoin-core.example','username'=>'rpcuser','password'=>'rpcpass']],
        'rpc_chain'=>'main','confirmations'=>2,'receiving_descriptor'=>$descriptor,
    ]];
    return new RuntimeConfig(
        '/tmp/descriptor.sqlite','/tmp/descriptor-locks','0123456789abcdef0123456789abcdef',false,
        'https://api.trongrid.io','','TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t','','',10,[],[],$bitcoin
    );
}
function preparedQueue(DescriptorHttp $http,array $addresses,bool $private=false,bool $ranged=true,bool $solvable=true,string $chain='main',?array $multipath=null):void{
    $http->queue[]=rpcResult(['chain'=>$chain,'blocks'=>900000]);
    $info=[
        'descriptor'=>'wpkh([73c5da0a/84h/0h/0h]xpub-canonical/0/*)#deadbeef',
        'checksum'=>'deadbeef','isrange'=>$ranged,'issolvable'=>$solvable,'hasprivatekeys'=>$private,
    ];
    if($multipath!==null)$info['multipath_expansion']=$multipath;
    $http->queue[]=rpcResult($info);
    if(!$private&&$ranged&&$solvable&&$chain==='main'&&($multipath===null||count($multipath)===0))$http->queue[]=rpcResult($addresses);
}

$s=new DescriptorSuite();

$s->run('watch-only descriptor derivation uses Bitcoin Core util RPC and BIP84 receive fixtures',function($t){
    $http=new DescriptorHttp();
    $addresses=[
        'bc1qcr8te4kr609gcawutmrza0j4xv80jy8z306fyu',
        'bc1qnjg0jd8228aq7egyzacy8cys3knf9xvrerkf9g',
    ];
    preparedQueue($http,$addresses);
    $registry=new ConfiguredBitcoinDescriptorSourceRegistry($http,descriptorConfig());
    $source=$registry->find('BITCOIN','BTC');if($source===null)throw new RuntimeException('source missing');
    $prepared=$source->prepare();$derived=$source->derive($prepared,0,2);
    $t->same($addresses,$derived);
    $t->same('getblockchaininfo',$http->calls[0]['payload']['method']);
    $t->same('getdescriptorinfo',$http->calls[1]['payload']['method']);
    $t->same('deriveaddresses',$http->calls[2]['payload']['method']);
    $t->same([0,1],$http->calls[2]['payload']['params'][1]);
    $t->same('Basic '.base64_encode('rpcuser:rpcpass'),$http->calls[0]['headers']['Authorization']);
});

$s->run('obvious extended private key is rejected locally before any RPC request',function($t){
    $http=new DescriptorHttp();
    $fakeXprv='xprv'.str_repeat('A',70);
    $source=(new ConfiguredBitcoinDescriptorSourceRegistry($http,descriptorConfig('wpkh('.$fakeXprv.'/0/*)')))->find('BITCOIN','BTC');
    $thrown=false;try{$source?->prepare();}catch(ReceivingAddressDerivationException $e){$thrown=true;$t->same('private_keys_forbidden',$e->reason);}
    $t->true($thrown);$t->same(0,count($http->calls));
});
$s->run('Bitcoin Core descriptor metadata remains authoritative private-key guard',function($t){
    $http=new DescriptorHttp();preparedQueue($http,[],true);
    $source=(new ConfiguredBitcoinDescriptorSourceRegistry($http,descriptorConfig('wpkh(opaque-private-fixture/0/*)')))->find('BITCOIN','BTC');
    $thrown=false;try{$source?->prepare();}catch(ReceivingAddressDerivationException $e){$thrown=true;$t->same('private_keys_forbidden',$e->reason);}
    $t->true($thrown);$t->same(2,count($http->calls));
});

$s->run('descriptor source requires ranged solvable single-path descriptor',function($t){
    $http=new DescriptorHttp();preparedQueue($http,[],false,false,true);
    $source=(new ConfiguredBitcoinDescriptorSourceRegistry($http,descriptorConfig()))->find('BITCOIN','BTC');
    $thrown=false;try{$source?->prepare();}catch(ReceivingAddressDerivationException $e){$thrown=true;$t->same('descriptor_not_ranged',$e->reason);}
    $t->true($thrown);

    $http2=new DescriptorHttp();preparedQueue($http2,[],false,true,true,'main',['a','b']);
    $source2=(new ConfiguredBitcoinDescriptorSourceRegistry($http2,descriptorConfig()))->find('BITCOIN','BTC');
    $thrown=false;try{$source2?->prepare();}catch(ReceivingAddressDerivationException $e){$thrown=true;$t->same('multipath_not_supported',$e->reason);}
    $t->true($thrown);
});

$s->run('descriptor source fails closed when derivation RPC points to wrong Bitcoin chain',function($t){
    $http=new DescriptorHttp();preparedQueue($http,[],false,true,true,'test');
    $source=(new ConfiguredBitcoinDescriptorSourceRegistry($http,descriptorConfig()))->find('BITCOIN','BTC');
    $thrown=false;try{$source?->prepare();}catch(ReceivingAddressDerivationException $e){$thrown=true;$t->same('provider_chain_mismatch',$e->reason);}
    $t->true($thrown);
});

$s->run('descriptor source rejects derived addresses for the wrong configured network',function($t){
    $http=new DescriptorHttp();preparedQueue($http,['tb1qfm7zv5xq27ucv3j3s5r4m9g3g6f9d3v7y5f6g7']);
    $source=(new ConfiguredBitcoinDescriptorSourceRegistry($http,descriptorConfig()))->find('BITCOIN','BTC');
    $prepared=$source?->prepare();$thrown=false;
    try{$source?->derive($prepared??[],0,1);}catch(ReceivingAddressDerivationException $e){$thrown=true;$t->same('invalid_derived_addresses',$e->reason);}
    $t->true($thrown);
});

$s->run('replenisher commits derived addresses then advances cursor without storing descriptor',function($t){
    $http=new DescriptorHttp();
    preparedQueue($http,[
        'bc1qcr8te4kr609gcawutmrza0j4xv80jy8z306fyu',
        'bc1qnjg0jd8228aq7egyzacy8cys3knf9xvrerkf9g',
    ]);
    $registry=new ConfiguredBitcoinDescriptorSourceRegistry($http,descriptorConfig());
    $states=new MemDerivationState();$addresses=new MemDerivedAddresses();
    $r=(new BitcoinDescriptorReplenisher($registry,$states,$addresses,new DescriptorLocks(),new DescriptorClock()))
        ->replenish('BITCOIN','BTC',2);
    $t->same(0,$r['start_index']);$t->same(1,$r['end_index']);$t->same(2,$r['next_index']);
    $t->same(2,$r['created']);$t->same(2,$r['inventory']['available']);
    $state=$states->state('BITCOIN','BTC','mainnet');
    $t->same(2,$state['next_index']);
    $t->same(64,strlen($state['descriptor_fingerprint']));
    $t->same(false,str_contains(json_encode($state,JSON_THROW_ON_ERROR),'xpub'));
    $t->same('watch-only index 0',array_values($addresses->rows)[0]['label']);
});

$s->run('replenisher continues from persisted cursor and never reuses prior index',function($t){
    $http=new DescriptorHttp();
    preparedQueue($http,[
        'bc1qcr8te4kr609gcawutmrza0j4xv80jy8z306fyu',
        'bc1qnjg0jd8228aq7egyzacy8cys3knf9xvrerkf9g',
    ]);
    preparedQueue($http,['bc1q8c6fshw2dlwun7ekn9qwf37cu2rn755upcp6el']);
    $registry=new ConfiguredBitcoinDescriptorSourceRegistry($http,descriptorConfig());
    $states=new MemDerivationState();$addresses=new MemDerivedAddresses();
    $service=new BitcoinDescriptorReplenisher($registry,$states,$addresses,new DescriptorLocks(),new DescriptorClock());
    $service->replenish('BITCOIN','BTC',2);
    $second=$service->replenish('BITCOIN','BTC',1);
    $t->same(2,$second['start_index']);$t->same(3,$second['next_index']);
    $deriveCalls=array_values(array_filter($http->calls,fn($c)=>$c['payload']['method']==='deriveaddresses'));
    $t->same([2,2],$deriveCalls[1]['payload']['params'][1]);
});

$s->run('descriptor fingerprint drift fails closed before new addresses enter inventory',function($t){
    $http=new DescriptorHttp();
    preparedQueue($http,['bc1qcr8te4kr609gcawutmrza0j4xv80jy8z306fyu']);
    $registry=new ConfiguredBitcoinDescriptorSourceRegistry($http,descriptorConfig());
    $states=new MemDerivationState();$addresses=new MemDerivedAddresses();
    $service=new BitcoinDescriptorReplenisher($registry,$states,$addresses,new DescriptorLocks(),new DescriptorClock());
    $service->replenish('BITCOIN','BTC',1);

    $state=$states->state('BITCOIN','BTC','mainnet');$state['descriptor_fingerprint']=str_repeat('a',64);
    $states->rows['BITCOIN:BTC:mainnet']=$state;
    $http->queue[]=rpcResult(['chain'=>'main','blocks'=>900000]);
    $http->queue[]=rpcResult([
      'descriptor'=>'wpkh([73c5da0a/84h/0h/0h]xpub-canonical/0/*)#deadbeef',
      'checksum'=>'deadbeef','isrange'=>true,'issolvable'=>true,'hasprivatekeys'=>false,
    ]);
    $thrown=false;try{$service->replenish('BITCOIN','BTC',1);}catch(ReceivingAddressDerivationException $e){$thrown=true;$t->same('descriptor_changed',$e->reason);}
    $t->true($thrown);$t->same(1,count($addresses->rows));
});

$s->run('derivation status exposes cursor and fingerprint but never configured descriptor',function($t){
    $http=new DescriptorHttp();preparedQueue($http,['bc1qcr8te4kr609gcawutmrza0j4xv80jy8z306fyu']);
    $registry=new ConfiguredBitcoinDescriptorSourceRegistry($http,descriptorConfig());
    $states=new MemDerivationState();$addresses=new MemDerivedAddresses();
    $service=new BitcoinDescriptorReplenisher($registry,$states,$addresses,new DescriptorLocks(),new DescriptorClock());
    $service->replenish('BITCOIN','BTC',1);
    $status=$service->status();
    $t->same(1,count($status));$t->same(true,$status[0]['initialized']);$t->same(1,$status[0]['next_index']);
    $encoded=json_encode($status,JSON_THROW_ON_ERROR);
    $t->same(false,str_contains($encoded,'xpub'));
    $t->same(false,str_contains($encoded,'canonical_descriptor'));
    $t->same(false,str_contains($encoded,'receiving_descriptor'));
});

exit($s->finish());
