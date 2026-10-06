<?php
require_once dirname(__DIR__,2).'/core/autoload.php';

use CryptoPaymentCore\Asset\AssetDefinition;
use CryptoPaymentCore\Asset\AssetKind;
use CryptoPaymentCore\Chain\ChainFamily;
use CryptoPaymentCore\Domain\Invoice\Invoice;
use CryptoPaymentCore\Domain\Invoice\InvoiceStatus;
use CryptoPaymentCore\Domain\Payment\Payment;
use CryptoPaymentCore\Domain\Payment\TokenAmount;
use CryptoPaymentCore\PaymentRequest\PaymentRequestBuilder;

final class WalletSuite {
    private int $p=0,$f=0;
    public function run(string $n,callable $fn):void{try{$fn($this);$this->p++;echo "PASS  $n\n";}catch(Throwable $e){$this->f++;echo "FAIL  $n\n      {$e->getMessage()}\n";}}
    public function same(mixed $e,mixed $a):void{if($e!==$a)throw new RuntimeException('expected '.var_export($e,true).', got '.var_export($a,true));}
    public function true(bool $v):void{$this->same(true,$v);}
    public function finish():int{echo "\n{$this->p} passed, {$this->f} failed\n";return $this->f?1:0;}
}
function walletPayment(string $chain,string $asset,int $decimals,string $raw,string $recipient,string $status=InvoiceStatus::WAITING_PAYMENT):Payment{
    $invoice=new Invoice(
        'inv_wallet',$chain,new TokenAmount($asset,$raw,$decimals),$recipient,'USD','1.00',
        new DateTimeImmutable('2026-10-06T00:00:00+00:00'),$status,null,null,null,null,null,null,false,
        new DateTimeImmutable('2026-10-06T00:15:00+00:00')
    );
    return new Payment('pay_wallet','order_wallet',$invoice);
}
function launch(PaymentRequestBuilder $b,Payment $p,AssetDefinition $asset):array{
    return $b->build($p,$asset)->walletLaunches;
}
function fixtureCase(array $fixture,string $id):array{
    foreach($fixture['cases'] as $case)if(($case['id']??'')===$id)return $case;
    throw new RuntimeException('fixture case missing: '.$id);
}
$fixture=json_decode(file_get_contents(__DIR__.'/fixtures/wallet-compatibility.json'),true,512,JSON_THROW_ON_ERROR);
$b=new PaymentRequestBuilder();
$s=new WalletSuite();

$s->run('compatibility fixture catalog carries reviewed primary-source evidence',function($t)use($fixture){
    $t->same(1,$fixture['version']);
    $t->same('2026-10-06',$fixture['reviewed_on']);
    foreach($fixture['sources'] as $source){
        $t->true(str_starts_with($source['url'],'https://'));
        $t->true(trim($source['claim'])!=='');
    }
});

$s->run('Trust Wallet Bitcoin mainnet launch uses c0 UAI and decimal amount',function($t)use($b,$fixture){
    $asset=new AssetDefinition('BITCOIN','mainnet',ChainFamily::BITCOIN,'BTC',8,AssetKind::NATIVE,'UTXO');
    $items=launch($b,walletPayment('BITCOIN','BTC',8,'12500000','1BoatSLRHtKNngkdXEeobR76b53LETtpyT'),$asset);
    $case=fixtureCase($fixture,'trust-bitcoin-mainnet');
    $t->same($case['expected_asset_uai'],'c0');
    $t->same('https://link.trustwallet.com/send?asset=c0&address=1BoatSLRHtKNngkdXEeobR76b53LETtpyT&amount=0.125',$items[0]['url']);
});

$s->run('Trust Wallet Ethereum native launch uses c60 UAI',function($t)use($b){
    $asset=new AssetDefinition('ETHEREUM','mainnet',ChainFamily::EVM,'ETH',18,AssetKind::NATIVE,'EVM_NATIVE',null,['chain_id'=>1]);
    $items=launch($b,walletPayment('ETHEREUM','ETH',18,'1000000000000000000','0x2222222222222222222222222222222222222222'),$asset);
    $t->same('https://link.trustwallet.com/send?asset=c60&address=0x2222222222222222222222222222222222222222&amount=1',$items[0]['url']);
});

$s->run('Trust Wallet ERC20 launch uses token UAI instead of ERC-681 contract call shape',function($t)use($b){
    $contract='0xaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    $asset=new AssetDefinition('ETHEREUM','mainnet',ChainFamily::EVM,'USDT',6,AssetKind::TOKEN,'ERC20',$contract,['chain_id'=>1]);
    $items=launch($b,walletPayment('ETHEREUM','USDT',6,'12500000','0x2222222222222222222222222222222222222222'),$asset);
    $t->same('https://link.trustwallet.com/send?asset=c60_t'.$contract.'&address=0x2222222222222222222222222222222222222222&amount=12.5',$items[0]['url']);
});

$s->run('Trust Wallet TRC20 launch normalizes internal TRON hex to wallet-facing Base58',function($t)use($b){
    $contract='TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';
    $hexRecipient='412222222222222222222222222222222222222222';
    $base58Recipient='TD5gsCwxykWsLN9aPrq2TAfNjByuZKYp4E';
    $asset=new AssetDefinition('TRON','mainnet',ChainFamily::TRON,'USDT',6,AssetKind::TOKEN,'TRC20',$contract);
    $request=$b->build(walletPayment('TRON','USDT',6,'12500000',$hexRecipient),$asset);
    $t->same('address_only',$request->uriStandard);
    $t->same(null,$request->walletUri);
    $t->same($hexRecipient,$request->qrPayload);
    $t->same('https://link.trustwallet.com/send?asset=c195_t'.$contract.'&address='.$base58Recipient.'&amount=12.5',$request->walletLaunches[0]['url']);
});

$s->run('unreviewed Trust Wallet chain mappings fail closed instead of guessing UAI',function($t)use($b){
    $asset=new AssetDefinition('BASE','mainnet',ChainFamily::EVM,'ETH',18,AssetKind::NATIVE,'EVM_NATIVE',null,['chain_id'=>8453]);
    $items=launch($b,walletPayment('BASE','ETH',18,'1000000000000000000','0x2222222222222222222222222222222222222222'),$asset);
    $t->same([],$items);
});

$s->run('non-payable requests expose no vendor launch links',function($t)use($b){
    $asset=new AssetDefinition('BITCOIN','mainnet',ChainFamily::BITCOIN,'BTC',8,AssetKind::NATIVE,'UTXO');
    $items=launch($b,walletPayment('BITCOIN','BTC',8,'12500000','1BoatSLRHtKNngkdXEeobR76b53LETtpyT',InvoiceStatus::PAID_CONFIRMED),$asset);
    $t->same([],$items);
});

$s->run('Phantom fixture uses Solana Pay standard handler instead of fabricated vendor payment URL',function($t)use($fixture){
    $case=fixtureCase($fixture,'phantom-solana-pay');
    $t->same('standard_uri_supported',$case['behavior']);
    $t->same('use_standard_solana_pay_uri',$case['project_action']);
    $t->same(null,$case['vendor_url']);
});

$s->run('MetaMask fixture requires connector integration instead of unverified static payment URL',function($t)use($fixture){
    $case=fixtureCase($fixture,'metamask-mobile');
    $t->same('integration_required',$case['behavior']);
    $t->same('do_not_invent_static_payment_url',$case['project_action']);
    $t->same(null,$case['vendor_url']);
});

exit($s->finish());
