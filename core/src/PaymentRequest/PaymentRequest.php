<?php
namespace CryptoPaymentCore\PaymentRequest;

use DateTimeImmutable;

final class PaymentRequest {
    public function __construct(
        public readonly string $paymentId,
        public readonly string $chainCode,
        public readonly string $networkCode,
        public readonly string $assetCode,
        public readonly int $assetDecimals,
        public readonly string $protocol,
        public readonly string $recipient,
        public readonly string $amountRaw,
        public readonly string $amount,
        public readonly ?string $tokenIdentifier,
        public readonly bool $payable,
        public readonly ?string $unpayableReason,
        public readonly string $uriStandard,
        public readonly ?string $walletUri,
        public readonly array $walletLaunches,
        public readonly ?string $qrPayload,
        public readonly string $qrMode,
        public readonly ?DateTimeImmutable $expiresAt,
        public readonly ?string $label,
        public readonly ?string $message,
        public readonly ?string $memo
    ) {}

    public function toArray(): array {
        return [
            'payment_id'=>$this->paymentId,
            'chain'=>$this->chainCode,
            'network'=>$this->networkCode,
            'asset'=>$this->assetCode,
            'asset_decimals'=>$this->assetDecimals,
            'protocol'=>$this->protocol,
            'recipient'=>$this->recipient,
            'amount_raw'=>$this->amountRaw,
            'amount'=>$this->amount,
            'token_identifier'=>$this->tokenIdentifier,
            'payable'=>$this->payable,
            'unpayable_reason'=>$this->unpayableReason,
            'uri_standard'=>$this->uriStandard,
            'wallet_uri'=>$this->walletUri,
            'wallet_launches'=>$this->walletLaunches,
            'qr_payload'=>$this->qrPayload,
            'qr_mode'=>$this->qrMode,
            'expires_at'=>$this->expiresAt?->format(DATE_ATOM),
            'label'=>$this->label,
            'message'=>$this->message,
            'memo'=>$this->memo,
        ];
    }
}
