<?php
namespace CryptoPaymentRuntime\Repository;

use CryptoPaymentCore\Contracts\PaymentRepository;
use CryptoPaymentCore\Domain\Invoice\Invoice;
use CryptoPaymentCore\Domain\Payment\Payment;
use CryptoPaymentCore\Domain\Payment\TokenAmount;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

final class SqlitePaymentRepository implements PaymentRepository {
    public function __construct(private readonly PDO $pdo) {}

    public function findById(string $paymentId): ?Payment {
        return $this->one('SELECT * FROM payments WHERE payment_id = :v LIMIT 1', $paymentId);
    }

    public function findByExternalReference(string $externalReference): ?Payment {
        return $this->one('SELECT * FROM payments WHERE external_reference = :v LIMIT 1', $externalReference);
    }

    public function save(Payment $payment): void {
        $i = $payment->invoice();
        $sql = <<<'SQL'
INSERT INTO payments (
 payment_id, external_reference, invoice_id, chain_code, token_code, token_decimals, asset_fingerprint,
 expected_amount_raw, receiver_address, fiat_currency, fiat_amount, created_at, status,
 transaction_hash, paid_amount_raw, paid_at, confirmed_at, failure_code,
 allow_partial, expires_at, accept_late_payment, track_overpayment, min_partial_amount_raw, grace_period_seconds, quote_id, updated_at
) VALUES (
 :payment_id, :external_reference, :invoice_id, :chain_code, :token_code, :token_decimals, :asset_fingerprint,
 :expected_amount_raw, :receiver_address, :fiat_currency, :fiat_amount, :created_at, :status,
 :transaction_hash, :paid_amount_raw, :paid_at, :confirmed_at, :failure_code,
 :allow_partial, :expires_at, :accept_late_payment, :track_overpayment, :min_partial_amount_raw, :grace_period_seconds, :quote_id, :updated_at
)
ON CONFLICT(payment_id) DO UPDATE SET
 external_reference=excluded.external_reference, invoice_id=excluded.invoice_id,
 chain_code=excluded.chain_code, token_code=excluded.token_code, token_decimals=excluded.token_decimals,
 asset_fingerprint=excluded.asset_fingerprint,
 expected_amount_raw=excluded.expected_amount_raw, receiver_address=excluded.receiver_address,
 fiat_currency=excluded.fiat_currency, fiat_amount=excluded.fiat_amount, created_at=excluded.created_at,
 status=excluded.status, transaction_hash=excluded.transaction_hash, paid_amount_raw=excluded.paid_amount_raw,
 paid_at=excluded.paid_at, confirmed_at=excluded.confirmed_at, failure_code=excluded.failure_code,
 allow_partial=excluded.allow_partial, expires_at=excluded.expires_at,
 accept_late_payment=excluded.accept_late_payment, track_overpayment=excluded.track_overpayment,
 min_partial_amount_raw=excluded.min_partial_amount_raw, grace_period_seconds=excluded.grace_period_seconds,
 quote_id=excluded.quote_id, updated_at=excluded.updated_at
SQL;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':payment_id'=>$payment->id(), ':external_reference'=>$payment->externalReference(), ':invoice_id'=>$i->id(),
            ':chain_code'=>$i->chainCode(), ':token_code'=>$i->tokenCode(), ':token_decimals'=>$i->expectedAmount()->decimals(),
            ':asset_fingerprint'=>$i->assetFingerprint(), ':expected_amount_raw'=>$i->expectedAmount()->raw(), ':receiver_address'=>$i->receiverAddress(),
            ':fiat_currency'=>$i->fiatCurrency(), ':fiat_amount'=>$i->fiatAmount(), ':created_at'=>$this->fmt($i->createdAt()),
            ':status'=>$i->status(), ':transaction_hash'=>$i->transactionHash(), ':paid_amount_raw'=>$i->paidAmount()?->raw(),
            ':paid_at'=>$i->paidAt() ? $this->fmt($i->paidAt()) : null, ':confirmed_at'=>$i->confirmedAt() ? $this->fmt($i->confirmedAt()) : null,
            ':failure_code'=>$i->failureCode(), ':allow_partial'=>$i->allowPartial()?1:0,
            ':expires_at'=>$i->expiresAt() ? $this->fmt($i->expiresAt()) : null,
            ':accept_late_payment'=>$i->acceptLatePayment()?1:0, ':track_overpayment'=>$i->trackOverpayment()?1:0,
            ':min_partial_amount_raw'=>$i->minPartialAmountRaw(), ':grace_period_seconds'=>$i->gracePeriodSeconds(),
            ':quote_id'=>$i->quoteId(),
            ':updated_at'=>$this->fmt(new DateTimeImmutable('now', new DateTimeZone('UTC'))),
        ]);
    }

    private function one(string $sql, string $value): ?Payment {
        $stmt = $this->pdo->prepare($sql); $stmt->execute([':v'=>$value]);
        $row = $stmt->fetch();
        return is_array($row) ? $this->hydrate($row) : null;
    }

    private function hydrate(array $r): Payment {
        $expected = new TokenAmount((string)$r['token_code'], (string)$r['expected_amount_raw'], (int)$r['token_decimals']);
        $paid = $r['paid_amount_raw'] !== null ? new TokenAmount((string)$r['token_code'], (string)$r['paid_amount_raw'], (int)$r['token_decimals']) : null;
        $invoice = new Invoice(
            (string)$r['invoice_id'], (string)$r['chain_code'], $expected, (string)$r['receiver_address'],
            (string)$r['fiat_currency'], (string)$r['fiat_amount'], $this->dt((string)$r['created_at']),
            (string)$r['status'], $r['transaction_hash'] !== null ? (string)$r['transaction_hash'] : null,
            $paid, $r['paid_at'] ? $this->dt((string)$r['paid_at']) : null,
            $r['confirmed_at'] ? $this->dt((string)$r['confirmed_at']) : null,
            $r['failure_code'] !== null ? (string)$r['failure_code'] : null,
            isset($r['asset_fingerprint']) && $r['asset_fingerprint'] !== null ? (string)$r['asset_fingerprint'] : null,
            !empty($r['allow_partial']),
            !empty($r['expires_at']) ? $this->dt((string)$r['expires_at']) : null,
            !empty($r['accept_late_payment']),
            !empty($r['track_overpayment']),
            isset($r['min_partial_amount_raw']) && $r['min_partial_amount_raw'] !== null ? (string)$r['min_partial_amount_raw'] : null,
            isset($r['grace_period_seconds']) ? (int)$r['grace_period_seconds'] : 0,
            isset($r['quote_id']) && $r['quote_id'] !== null ? (string)$r['quote_id'] : null
        );
        return new Payment((string)$r['payment_id'], (string)$r['external_reference'], $invoice);
    }

    private function dt(string $v): DateTimeImmutable { return new DateTimeImmutable($v, new DateTimeZone('UTC')); }
    private function fmt(DateTimeImmutable $v): string { return $v->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM); }
}
