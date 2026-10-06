<?php
require_once dirname(__DIR__, 2) . '/runtime/autoload.php';

use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Evm\EvmErc20Verifier;
use CryptoPaymentCore\Evm\EvmNativeVerifier;
use CryptoPaymentCore\Http\HttpResponse;
use CryptoPaymentRuntime\Asset\ConfiguredAssetRegistry;
use CryptoPaymentRuntime\Asset\EvmPresetCatalog;
use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Verifier\ConfiguredVerifierRegistry;

final class PresetHttp implements HttpClient {
    public function get(string $url,array $headers=[],int $timeoutSeconds=20):HttpResponse {
        throw new RuntimeException('GET not expected.');
    }
    public function postJson(string $url,array $payload,array $headers=[],int $timeoutSeconds=20):HttpResponse {
        throw new RuntimeException('POST not expected.');
    }
}
final class PresetSuite {
    private int $p=0,$f=0;
    public function run(string $n,callable $fn):void{try{$fn($this);$this->p++;echo "PASS  $n\n";}catch(Throwable $e){$this->f++;echo "FAIL  $n\n      {$e->getMessage()}\n";}}
    public function same(mixed $e,mixed $a,string $m=''):void{if($e!==$a)throw new RuntimeException(($m?$m.' — ':'').'expected '.var_export($e,true).', got '.var_export($a,true));}
    public function true(bool $v,string $m=''):void{$this->same(true,$v,$m);}
    public function finish():int{echo "\n{$this->p} passed, {$this->f} failed\n";return $this->f?1:0;}
}
function presetConfig(array $presets,array $custom=[]):RuntimeConfig {
    return new RuntimeConfig(
        '/tmp/preset.sqlite','/tmp/preset-locks','0123456789abcdef0123456789abcdef',false,
        'https://api.trongrid.io','','TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t','','',10,
        $custom,[],[],[],2,300,120,0,900,0,[],$presets
    );
}
function presetById(array $rows,string $id):array {
    foreach($rows as $row)if(($row['id']??'')===$id)return $row;
    throw new RuntimeException('missing preset '.$id);
}

$s=new PresetSuite();

$s->run('reviewed EVM preset catalog locks the initial seven canonical identities',function($t){
    $rows=EvmPresetCatalog::publicCatalog();
    $t->same(7,count($rows));
    $eth=presetById($rows,'ethereum-eth');
    $t->same(1,$eth['chain_id']);$t->same('ETH',$eth['asset']);$t->same(18,$eth['decimals']);$t->same(null,$eth['contract']);

    $usdc=presetById($rows,'ethereum-usdc');
    $t->same(1,$usdc['chain_id']);$t->same(6,$usdc['decimals']);
    $t->same('0xa0b86991c6218b36c1d19d4a2e9eb0ce3606eb48',strtolower($usdc['contract']));

    $usdt=presetById($rows,'ethereum-usdt');
    $t->same(6,$usdt['decimals']);
    $t->same('0xdac17f958d2ee523a2206206994597c13d831ec7',strtolower($usdt['contract']));

    $base=presetById($rows,'base-usdc');
    $t->same(8453,$base['chain_id']);
    $t->same('0x833589fcd6edb6e08f4c7c32d4f71b54bda02913',strtolower($base['contract']));

    $arb=presetById($rows,'arbitrum-usdc');
    $t->same(42161,$arb['chain_id']);
    $t->same('0xaf88d065e77c8cc2239327c5edb3a432268e5831',strtolower($arb['contract']));
});

$s->run('preset expansion locks identity while accepting explicit RPC and confirmation policy',function($t){
    $rows=EvmPresetCatalog::expand([[
        'preset'=>'base-usdc',
        'rpc_urls'=>['https://base-a.example','https://base-b.example'],
        'confirmations'=>15,
    ]]);
    $t->same(1,count($rows));$row=$rows[0];
    $t->same('BASE',$row['chain']);$t->same('USDC',$row['asset']);$t->same(8453,$row['chain_id']);
    $t->same(6,$row['decimals']);$t->same(15,$row['confirmations']);
    $t->same(['https://base-a.example','https://base-b.example'],$row['rpc_urls']);
});

$s->run('preset entries reject attempts to override reviewed identity fields',function($t){
    foreach([
        ['preset'=>'ethereum-usdc','rpc_url'=>'https://rpc.example','confirmations'=>12,'contract'=>'0x1111111111111111111111111111111111111111'],
        ['preset'=>'ethereum-usdc','rpc_url'=>'https://rpc.example','confirmations'=>12,'chain_id'=>8453],
        ['preset'=>'ethereum-usdc','rpc_url'=>'https://rpc.example','confirmations'=>12,'decimals'=>18],
    ] as $entry){
        $thrown=false;try{EvmPresetCatalog::expand([$entry]);}catch(InvalidArgumentException){$thrown=true;}
        $t->true($thrown);
    }
});

$s->run('preset entries require explicit RPC source and confirmation policy',function($t){
    $cases=[
      ['preset'=>'ethereum-eth','confirmations'=>12],
      ['preset'=>'ethereum-eth','rpc_url'=>'https://rpc.example'],
      ['preset'=>'ethereum-eth','rpc_url'=>'https://a.example','rpc_urls'=>['https://b.example'],'confirmations'=>12],
    ];
    foreach($cases as $entry){
        $thrown=false;try{EvmPresetCatalog::expand([$entry]);}catch(InvalidArgumentException){$thrown=true;}
        $t->true($thrown);
    }
});

$s->run('unknown preset fails closed instead of accepting an unreviewed asset identity',function($t){
    $thrown=false;
    try{EvmPresetCatalog::expand([['preset'=>'optimism-usdc','rpc_url'=>'https://rpc.example','confirmations'=>12]]);}
    catch(InvalidArgumentException){$thrown=true;}
    $t->true($thrown);
});

$s->run('runtime asset and verifier registries consume preset-expanded definitions',function($t){
    $cfg=presetConfig([
      ['preset'=>'ethereum-usdc','rpc_url'=>'https://eth.example','confirmations'=>12],
      ['preset'=>'base-eth','rpc_url'=>'https://base.example','confirmations'=>5],
    ]);
    $assets=new ConfiguredAssetRegistry($cfg);
    $t->same('0xa0b86991c6218b36c1d19d4a2e9eb0ce3606eb48',$assets->find('ETHEREUM','USDC')->contractIdentifier());
    $t->same('native',$assets->find('BASE','ETH')->kind());

    $verifiers=new ConfiguredVerifierRegistry(new PresetHttp(),$cfg);
    $t->true($verifiers->forAsset('ETHEREUM','USDC') instanceof EvmErc20Verifier);
    $t->true($verifiers->forAsset('BASE','ETH') instanceof EvmNativeVerifier);
});

$s->run('custom and preset assets cannot silently define the same chain asset twice',function($t){
    $custom=[[
      'chain'=>'ETHEREUM','network'=>'mainnet','asset'=>'USDC','decimals'=>6,'kind'=>'token',
      'contract'=>'0xa0b86991c6218b36c1d19d4a2e9eb0ce3606eb48',
      'rpc_url'=>'https://custom.example','chain_id'=>1,'confirmations'=>12,
    ]];
    $cfg=presetConfig([
      ['preset'=>'ethereum-usdc','rpc_url'=>'https://preset.example','confirmations'=>12],
    ],$custom);
    $thrown=false;try{new ConfiguredAssetRegistry($cfg);}catch(InvalidArgumentException){$thrown=true;}
    $t->true($thrown);
});

exit($s->finish());
