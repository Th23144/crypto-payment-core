<?php
namespace CryptoPaymentRuntime\Quote;

use DateTimeImmutable;
use CryptoPaymentCore\Quote\Quote;

final class QuoteView {
    public static function from(Quote $q, DateTimeImmutable $now, ?string $consumedPaymentId=null):array {
        $status=$consumedPaymentId!==null?'consumed':($q->isExpired($now)?'expired':'active');
        return [
            'id'=>$q->id(),
            'status'=>$status,
            'asset_id'=>$q->chainCode().':'.$q->assetCode(),
            'chain'=>$q->chainCode(),
            'asset'=>$q->assetCode(),
            'asset_decimals'=>$q->assetDecimals(),
            'fiat_currency'=>$q->fiatCurrency(),
            'fiat_amount'=>$q->fiatAmount(),
            'fiat_per_asset_rate'=>$q->fiatPerAssetRate(),
            'base_amount_raw'=>$q->baseAmountRaw(),
            'expected_amount_raw'=>$q->expectedAmountRaw(),
            'expected_amount'=>$q->expectedAmount()->decimal(),
            'spread_bps'=>$q->spreadBps(),
            'created_at'=>$q->createdAt()->format(DATE_ATOM),
            'expires_at'=>$q->expiresAt()->format(DATE_ATOM),
            'sources'=>$q->sources(),
            'rejected_sources'=>$q->rejectedSources(),
            'consumed_payment_id'=>$consumedPaymentId,
        ];
    }
}
