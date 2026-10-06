<?php
namespace CryptoPaymentCore\PaymentRequest;

use CryptoPaymentCore\Asset\AssetDefinition;
use CryptoPaymentCore\Asset\AssetKind;
use CryptoPaymentCore\Chain\ChainFamily;
use CryptoPaymentCore\Domain\Invoice\InvoiceStatus;
use CryptoPaymentCore\Domain\Payment\Payment;
use CryptoPaymentCore\Domain\Payment\TokenAmount;

final class PaymentRequestBuilder {
    public function build(
        Payment $payment,
        AssetDefinition $asset,
        ?string $label = null,
        ?string $message = null,
        ?string $memo = null
    ): PaymentRequest {
        $invoice=$payment->invoice();
        if($invoice->chainCode()!==$asset->chainCode()||$invoice->tokenCode()!==$asset->assetCode()) {
            throw new \InvalidArgumentException('Payment asset does not match Payment Request asset.');
        }

        $label=$this->clean($label,80);
        $message=$this->clean($message,160);
        $memo=$this->clean($memo,100);

        $payable=in_array($invoice->status(),[
            InvoiceStatus::WAITING_PAYMENT,
            InvoiceStatus::PARTIALLY_PAID,
            InvoiceStatus::VERIFICATION_FAILED,
        ],true);
        $reason=$payable?null:$invoice->status();

        $amountRaw=$invoice->remainingAmountRaw();
        $amount=(new TokenAmount($asset->assetCode(),$amountRaw,$asset->decimals()))->decimal();
        $amount=$this->trimDecimal($amount);

        [$standard,$uri]=$this->walletUri($asset,$invoice->receiverAddress(),$amountRaw,$amount,$label,$message,$memo);
        $walletLaunches=(new WalletLaunchBuilder())->build(
            $asset,
            $invoice->receiverAddress(),
            $amount,
            $payable
        );

        return new PaymentRequest(
            $payment->id(),
            $asset->chainCode(),
            $asset->networkCode(),
            $asset->assetCode(),
            $asset->decimals(),
            $asset->protocol(),
            $invoice->receiverAddress(),
            $amountRaw,
            $amount,
            $asset->contractIdentifier(),
            $payable,
            $reason,
            $standard,
            $payable?$uri:null,
            $walletLaunches,
            $payable?($uri??$invoice->receiverAddress()):null,
            $uri!==null?'wallet_uri':'address_only',
            $invoice->effectiveExpiresAt(),
            $label,
            $message,
            $memo
        );
    }

    private function walletUri(
        AssetDefinition $asset,
        string $recipient,
        string $amountRaw,
        string $amount,
        ?string $label,
        ?string $message,
        ?string $memo
    ): array {
        if($asset->chainFamily()===ChainFamily::BITCOIN) {
            // BIP-321 modernizes/replaces BIP-21. Keep conservative address-only
            // output off mainnet until network-specific URI behavior is fully
            // covered by conformance fixtures.
            if(strtolower($asset->networkCode())!=='mainnet') return ['address_only',null];
            $params=['amount'=>$amount];
            if($label!==null)$params['label']=$label;
            if($message!==null)$params['message']=$message;
            return ['BIP-321','bitcoin:'.$recipient.'?'.http_build_query($params,'','&',PHP_QUERY_RFC3986)];
        }

        if($asset->chainFamily()===ChainFamily::EVM) {
            $chainId=(int)($asset->paymentUriMetadata()['chain_id']??0);
            if($chainId<1)return ['address_only',null];

            if($asset->kind()===AssetKind::NATIVE) {
                return ['ERC-681','ethereum:'.$recipient.'@'.$chainId.'?value='.$amountRaw];
            }

            $contract=$asset->contractIdentifier();
            if($contract===null||$contract==='')return ['address_only',null];
            return [
                'ERC-681',
                'ethereum:'.$contract.'@'.$chainId.'/transfer?address='.rawurlencode($recipient).'&uint256='.$amountRaw
            ];
        }

        if($asset->chainFamily()===ChainFamily::SOLANA) {
            $params=['amount'=>$amount];
            if($asset->kind()===AssetKind::TOKEN&&$asset->contractIdentifier()!==null) {
                $params['spl-token']=$asset->contractIdentifier();
            }
            if($label!==null)$params['label']=$label;
            if($message!==null)$params['message']=$message;
            if($memo!==null)$params['memo']=$memo;
            return ['Solana Pay','solana:'.$recipient.'?'.http_build_query($params,'','&',PHP_QUERY_RFC3986)];
        }

        // No universal TRON payment-URI standard is assumed. QR can still carry
        // the public receiving address while amount/asset remain explicit fields.
        return ['address_only',null];
    }

    private function trimDecimal(string $value):string {
        if(!str_contains($value,'.'))return $value;
        $value=rtrim(rtrim($value,'0'),'.');
        return $value===''?'0':$value;
    }

    private function clean(?string $value,int $max):?string {
        if($value===null)return null;
        $value=trim($value);
        if($value==='')return null;
        if(strlen($value)>$max)throw new \InvalidArgumentException('Payment request display field is too long.');
        return $value;
    }
}
