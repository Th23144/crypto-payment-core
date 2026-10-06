<?php
namespace CryptoPaymentRuntime\Checkout;

use DateTimeImmutable;
use CryptoPaymentCore\Asset\AssetDefinition;
use CryptoPaymentCore\Domain\Invoice\InvoiceStatus;
use CryptoPaymentCore\Domain\Payment\Payment;
use CryptoPaymentCore\PaymentRequest\PaymentRequestBuilder;

final class CheckoutSessionView {
    public static function from(
        CheckoutSession $session,
        Payment $payment,
        AssetDefinition $asset,
        PaymentRequestBuilder $builder,
        DateTimeImmutable $now,
        bool $includePrivate=false
    ):array {
        $request=$builder->build($payment,$asset,$session->label,$session->message,$session->memo)->toArray();
        $expired=$session->isExpired($now);

        if($expired) {
            $request['payable']=false;
            $request['unpayable_reason']='checkout_session_expired';
            $request['wallet_uri']=null;
            $request['wallet_launches']=[];
            $request['qr_payload']=null;
        }

        $paymentStatus=$payment->status();
        $status='open';
        if($expired)$status='expired';
        elseif(in_array($paymentStatus,[InvoiceStatus::PAID_CONFIRMED,InvoiceStatus::PAID_OVERPAID],true))$status='completed';
        elseif($paymentStatus===InvoiceStatus::EXPIRED)$status='payment_expired';
        elseif($paymentStatus===InvoiceStatus::CANCELLED)$status='cancelled';
        elseif($paymentStatus===InvoiceStatus::MANUAL_REVIEW)$status='manual_review';
        elseif($paymentStatus===InvoiceStatus::LATE_PAYMENT)$status='late_payment';

        $out=[
            'id'=>$session->id,
            'status'=>$status,
            'created_at'=>$session->createdAt->format(DATE_ATOM),
            'expires_at'=>$session->expiresAt->format(DATE_ATOM),
            'payment_status'=>$paymentStatus,
            'payment_request'=>$request,
        ];
        if($includePrivate) {
            $out['public_token']=$session->publicToken;
            $out['public_path']='/public/checkout-sessions/'.$session->publicToken;
            $out['payment_id']=$session->paymentId;
        } else {
            unset($out['payment_request']['payment_id']);
        }
        return $out;
    }
}
