<?php
require_once dirname(__DIR__,2).'/core/autoload.php';

use CryptoPaymentCore\Asset\AssetDefinition;
use CryptoPaymentCore\Asset\AssetKind;
use CryptoPaymentCore\Chain\ChainFamily;
use CryptoPaymentCore\Domain\Invoice\Invoice;
use CryptoPaymentCore\Domain\Invoice\InvoiceStatus;
use CryptoPaymentCore\Domain\Payment\Payment;
use CryptoPaymentCore\Domain\Payment\TokenAmount;
use CryptoPaymentCore\Domain\Transaction\Transaction;
use CryptoPaymentCore\PaymentRequest\PaymentRequestBuilder;

final class S {
    private int $p=0,$f=0;
    public function run(string $n,callable $fn):void{try{$fn($this);$this->p++;echo "PASS  $n\n";}catch(Throwable $e){$this->f++;echo "FAIL  $n\n      {$e->getMessage()}\n";}}
    public function same(mixed $e,mixed $a):void{if($e!==$a)throw new RuntimeException('expected '.var_export($e,true).', got '.var_export($a,true));}
    public function true(mixed $v):void{$this->same(true,$v);}
    public function finish():int{echo "\n{$this->p} passed, {$this->f} failed\n";return $this->f?1:0;}
}
function payment(string $chain,string $asset,int $decimals,string $raw,string $receiver,string $status=InvoiceStatus::WAITING_PAYMENT,?string $paidRaw=null):Payment{
    $expected=new TokenAmount($asset,$raw,$decimals);
    $paid=$paidRaw!==null?new TokenAmount($asset,$paidRaw,$decimals):null;
    $invoice=new Invoice(
        'inv_1',$chain,$expected,$receiver,'USD','100',new DateTimeImmutable('2026-10-06T05:00:00+00:00'),
        $status,null,$paid,null,null,null,null,false,new DateTimeImmutable('2026-10-06T05:15:00+00:00')
    );
    return new Payment('pay_1','order_1',$invoice);
}
$b=new PaymentRequestBuilder();
$s=new S();

$s->run('Bitcoin mainnet emits BIP-321 amount label and message',function($t)use($b){
    $asset=new AssetDefinition('BITCOIN','mainnet',ChainFamily::BITCOIN,'BTC',8,AssetKind::NATIVE,'UTXO');
    $r=$b->build(payment('BITCOIN','BTC',8,'12500000','1BoatSLRHtKNngkdXEeobR76b53LETtpyT'),$asset,'Store','Order 42');
    $t->same('BIP-321',$r->uriStandard);
    $t->same('0.125',$r->amount);
    $t->same('bitcoin:1BoatSLRHtKNngkdXEeobR76b53LETtpyT?amount=0.125&label=Store&message=Order%2042',$r->walletUri);
});
$s->run('EVM native emits ERC-681 atomic value with chain id',function($t)use($b){
    $asset=new AssetDefinition('ETHEREUM','mainnet',ChainFamily::EVM,'ETH',18,AssetKind::NATIVE,'EVM_NATIVE',null,['chain_id'=>1]);
    $r=$b->build(payment('ETHEREUM','ETH',18,'1000000000000000000','0x2222222222222222222222222222222222222222'),$asset);
    $t->same('ERC-681',$r->uriStandard);
    $t->same('ethereum:0x2222222222222222222222222222222222222222@1?value=1000000000000000000',$r->walletUri);
});
$s->run('ERC20 emits ERC-681 transfer request against token contract',function($t)use($b){
    $asset=new AssetDefinition('ETHEREUM','mainnet',ChainFamily::EVM,'USDT',6,AssetKind::TOKEN,'ERC20','0xaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',['chain_id'=>1]);
    $r=$b->build(payment('ETHEREUM','USDT',6,'12500000','0x2222222222222222222222222222222222222222'),$asset);
    $t->same('ethereum:0xaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa@1/transfer?address=0x2222222222222222222222222222222222222222&uint256=12500000',$r->walletUri);
});
$s->run('Solana native emits Solana Pay transfer request',function($t)use($b){
    $recipient='7YttLkHDoV9ZC3Bf8V6sY9S5TCeCKcq4Yx4dAKqW8m2q';
    $asset=new AssetDefinition('SOLANA','mainnet-beta',ChainFamily::SOLANA,'SOL',9,AssetKind::NATIVE,'SOLANA_NATIVE');
    $r=$b->build(payment('SOLANA','SOL',9,'1000000000',$recipient),$asset,'Store','Order 42','memo-42');
    $t->same('Solana Pay',$r->uriStandard);
    $t->same('solana:'.$recipient.'?amount=1&label=Store&message=Order%2042&memo=memo-42',$r->walletUri);
});
$s->run('SPL token includes mint in Solana Pay request',function($t)use($b){
    $recipient='7YttLkHDoV9ZC3Bf8V6sY9S5TCeCKcq4Yx4dAKqW8m2q';
    $mint='EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v';
    $asset=new AssetDefinition('SOLANA','mainnet-beta',ChainFamily::SOLANA,'USDC',6,AssetKind::TOKEN,'SPL',$mint);
    $r=$b->build(payment('SOLANA','USDC',6,'10500000',$recipient),$asset);
    $t->same('solana:'.$recipient.'?amount=10.5&spl-token='.$mint,$r->walletUri);
});
$s->run('TRON stays address-only instead of inventing unsupported wallet URI',function($t)use($b){
    $asset=new AssetDefinition('TRON','mainnet',ChainFamily::TRON,'USDT',6,AssetKind::TOKEN,'TRC20','TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t');
    $r=$b->build(payment('TRON','USDT',6,'12500000','TQn9Y2khEsLJW1ChVWFMSMeRDow5KcbLSE'),$asset);
    $t->same('address_only',$r->uriStandard);
    $t->same(null,$r->walletUri);
    $t->same('TQn9Y2khEsLJW1ChVWFMSMeRDow5KcbLSE',$r->qrPayload);
});
$s->run('partial payment request refreshes QR amount to remaining balance',function($t)use($b){
    $asset=new AssetDefinition('BITCOIN','mainnet',ChainFamily::BITCOIN,'BTC',8,AssetKind::NATIVE,'UTXO');
    $r=$b->build(payment('BITCOIN','BTC',8,'10000000','1BoatSLRHtKNngkdXEeobR76b53LETtpyT',InvoiceStatus::PARTIALLY_PAID,'2500000'),$asset);
    $t->same('7500000',$r->amountRaw);
    $t->same('0.075',$r->amount);
});
$s->run('paid payment disables wallet URI and QR payload',function($t)use($b){
    $asset=new AssetDefinition('BITCOIN','mainnet',ChainFamily::BITCOIN,'BTC',8,AssetKind::NATIVE,'UTXO');
    $r=$b->build(payment('BITCOIN','BTC',8,'10000000','1BoatSLRHtKNngkdXEeobR76b53LETtpyT',InvoiceStatus::PAID_CONFIRMED,'10000000'),$asset);
    $t->same(false,$r->payable);$t->same(null,$r->walletUri);$t->same(null,$r->qrPayload);
});

exit($s->finish());
