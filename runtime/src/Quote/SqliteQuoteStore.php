<?php
namespace CryptoPaymentRuntime\Quote;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use CryptoPaymentCore\Quote\Quote;

final class SqliteQuoteStore implements QuoteStore {
    public function __construct(private readonly PDO $pdo) {}

    public function save(Quote $q, string $idempotencyKey, string $requestHash): void {
        $stmt=$this->pdo->prepare(<<<'SQL'
INSERT INTO quotes(
 quote_id,idempotency_key,request_hash,chain_code,asset_code,asset_decimals,asset_fingerprint,
 fiat_currency,fiat_amount,fiat_per_asset_rate,base_amount_raw,expected_amount_raw,spread_bps,
 created_at,expires_at,sources_json,rejected_sources_json
) VALUES(
 :id,:ik,:rh,:c,:a,:d,:fp,:fc,:fa,:rate,:base,:expected,:spread,:created,:expires,:sources,:rejected
)
SQL);
        $stmt->execute([
            ':id'=>$q->id(),':ik'=>$idempotencyKey,':rh'=>$requestHash,
            ':c'=>$q->chainCode(),':a'=>$q->assetCode(),':d'=>$q->assetDecimals(),':fp'=>$q->assetFingerprint(),
            ':fc'=>$q->fiatCurrency(),':fa'=>$q->fiatAmount(),':rate'=>$q->fiatPerAssetRate(),
            ':base'=>$q->baseAmountRaw(),':expected'=>$q->expectedAmountRaw(),':spread'=>$q->spreadBps(),
            ':created'=>$this->fmt($q->createdAt()),':expires'=>$this->fmt($q->expiresAt()),
            ':sources'=>json_encode($q->sources(),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
            ':rejected'=>json_encode($q->rejectedSources(),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
        ]);
    }

    public function findById(string $quoteId): ?Quote {
        $stmt=$this->pdo->prepare('SELECT * FROM quotes WHERE quote_id=:id LIMIT 1');
        $stmt->execute([':id'=>$quoteId]);
        $row=$stmt->fetch();
        return is_array($row)?$this->hydrate($row):null;
    }

    public function findByIdempotencyKey(string $key): ?array {
        $stmt=$this->pdo->prepare('SELECT * FROM quotes WHERE idempotency_key=:k LIMIT 1');
        $stmt->execute([':k'=>$key]);
        $row=$stmt->fetch();
        return is_array($row)?array('request_hash'=>(string)$row['request_hash'],'quote'=>$this->hydrate($row)):null;
    }

    public function consumedPaymentId(string $quoteId): ?string {
        $stmt=$this->pdo->prepare('SELECT consumed_payment_id FROM quotes WHERE quote_id=:id LIMIT 1');
        $stmt->execute([':id'=>$quoteId]);
        $value=$stmt->fetchColumn();
        return is_string($value)&&$value!==''?$value:null;
    }

    public function consume(string $quoteId,string $paymentId,DateTimeImmutable $now):string {
        $stmt=$this->pdo->prepare(
            'UPDATE quotes SET consumed_payment_id=:p, consumed_at=:t
             WHERE quote_id=:id AND consumed_payment_id IS NULL AND expires_at>=:t'
        );
        $time=$this->fmt($now);
        $stmt->execute([':p'=>$paymentId,':t'=>$time,':id'=>$quoteId]);
        if($stmt->rowCount()===1)return 'consumed';

        $stmt=$this->pdo->prepare('SELECT expires_at,consumed_payment_id FROM quotes WHERE quote_id=:id LIMIT 1');
        $stmt->execute([':id'=>$quoteId]);
        $row=$stmt->fetch();
        if(!is_array($row))return 'not_found';
        if((string)($row['consumed_payment_id']??'')===$paymentId)return 'already_consumed_same';
        if(!empty($row['consumed_payment_id']))return 'already_consumed_other';
        return $this->dt((string)$row['expires_at'])<$now?'expired':'not_found';
    }

    private function hydrate(array $r):Quote {
        return new Quote(
            (string)$r['quote_id'],(string)$r['chain_code'],(string)$r['asset_code'],(int)$r['asset_decimals'],
            $r['asset_fingerprint']!==null?(string)$r['asset_fingerprint']:null,
            (string)$r['fiat_currency'],(string)$r['fiat_amount'],(string)$r['fiat_per_asset_rate'],
            (string)$r['base_amount_raw'],(string)$r['expected_amount_raw'],(int)$r['spread_bps'],
            $this->dt((string)$r['created_at']),$this->dt((string)$r['expires_at']),
            json_decode((string)$r['sources_json'],true,64,JSON_THROW_ON_ERROR),
            json_decode((string)$r['rejected_sources_json'],true,64,JSON_THROW_ON_ERROR)
        );
    }
    private function dt(string $v):DateTimeImmutable{return new DateTimeImmutable($v,new DateTimeZone('UTC'));}
    private function fmt(DateTimeImmutable $v):string{return $v->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);}
}
