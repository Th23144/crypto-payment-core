<?php
namespace CryptoPaymentRuntime\Api;

use CryptoPaymentCore\Domain\Payment\Payment;
use DateTimeImmutable;

final class PaymentView {
    public static function from(Payment $p): array {
        $i=$p->invoice();
        return [
            'id'=>$p->id(), 'external_reference'=>$p->externalReference(), 'status'=>$p->status(),
            'invoice'=>[
                'id'=>$i->id(), 'asset_id'=>$i->chainCode().':'.$i->tokenCode(), 'chain'=>$i->chainCode(),
                'asset'=>$i->tokenCode(), 'asset_decimals'=>$i->expectedAmount()->decimals(),
                'token'=>$i->tokenCode(), 'token_decimals'=>$i->expectedAmount()->decimals(), 'expected_amount_raw'=>$i->expectedAmount()->raw(),
                'expected_amount'=>$i->expectedAmount()->decimal(), 'receiver_address'=>$i->receiverAddress(),
                'fiat_currency'=>$i->fiatCurrency(), 'fiat_amount'=>$i->fiatAmount(), 'quote_id'=>$i->quoteId(),
                'created_at'=>self::dt($i->createdAt()), 'transaction_hash'=>$i->transactionHash(),
                'paid_amount_raw'=>$i->paidAmount()?->raw(), 'paid_amount'=>$i->paidAmount()?->decimal(),
                'paid_at'=>$i->paidAt()?->format(DATE_ATOM), 'confirmed_at'=>$i->confirmedAt()?->format(DATE_ATOM),
                'failure_code'=>$i->failureCode(), 'remaining_amount_raw'=>$i->remainingAmountRaw(),
                'payment_policy'=>[
                    'allow_partial'=>$i->allowPartial(),
                    'min_partial_amount_raw'=>$i->minPartialAmountRaw(),
                    'expires_at'=>$i->expiresAt()?->format(DATE_ATOM),
                    'grace_period_seconds'=>$i->gracePeriodSeconds(),
                    'effective_expires_at'=>$i->effectiveExpiresAt()?->format(DATE_ATOM),
                    'accept_late_payment'=>$i->acceptLatePayment(),
                    'track_overpayment'=>$i->trackOverpayment(),
                ],
            ]
        ];
    }
    private static function dt(DateTimeImmutable $d): string { return $d->format(DATE_ATOM); }
}
