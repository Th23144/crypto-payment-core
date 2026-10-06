<?php
namespace CryptoPaymentCore\PaymentRequest;

use CryptoPaymentCore\Asset\AssetDefinition;
use CryptoPaymentCore\Asset\AssetKind;
use CryptoPaymentCore\Chain\ChainFamily;
use CryptoPaymentCore\Tron\AddressCodec as TronAddressCodec;

final class WalletLaunchBuilder {
    public const TRUST_WALLET = 'trust_wallet';

    public function build(
        AssetDefinition $asset,
        string $recipient,
        string $amount,
        bool $payable
    ): array {
        if(!$payable) return [];

        $trustAsset=$this->trustWalletAssetId($asset);
        if($trustAsset===null) return [];

        $displayRecipient=$recipient;
        if($asset->chainFamily()===ChainFamily::TRON) {
            $displayRecipient=TronAddressCodec::formatForDisplay($recipient);
            if($displayRecipient===''||$displayRecipient[0]!=='T') return [];
        }

        $url='https://link.trustwallet.com/send?'.http_build_query([
            'asset'=>$trustAsset,
            'address'=>$displayRecipient,
            'amount'=>$amount,
        ],'','&',PHP_QUERY_RFC3986);

        return [[
            'id'=>self::TRUST_WALLET,
            'label'=>'Trust Wallet',
            'mode'=>'vendor_deeplink',
            'url'=>$url,
        ]];
    }

    private function trustWalletAssetId(AssetDefinition $asset):?string {
        if(strtolower($asset->networkCode())!=='mainnet') return null;

        if(
            $asset->chainFamily()===ChainFamily::BITCOIN
            && $asset->chainCode()==='BITCOIN'
            && $asset->kind()===AssetKind::NATIVE
        ) {
            return 'c0';
        }

        if(
            $asset->chainFamily()===ChainFamily::EVM
            && $asset->chainCode()==='ETHEREUM'
        ) {
            return $this->trustWalletUai('c60',$asset);
        }

        if(
            $asset->chainFamily()===ChainFamily::TRON
            && $asset->chainCode()==='TRON'
        ) {
            return $this->trustWalletUai('c195',$asset);
        }

        return null;
    }

    private function trustWalletUai(string $coinId,AssetDefinition $asset):?string {
        if($asset->kind()===AssetKind::NATIVE) return $coinId;
        $token=$asset->contractIdentifier();
        if($token===null||trim($token)==='') return null;
        return $coinId.'_t'.$token;
    }
}
