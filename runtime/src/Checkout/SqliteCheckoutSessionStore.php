<?php
namespace CryptoPaymentRuntime\Checkout;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

final class SqliteCheckoutSessionStore implements CheckoutSessionStore {
    public function __construct(private readonly PDO $pdo) {}

    public function save(CheckoutSession $s,string $key,string $hash):void {
        $stmt=$this->pdo->prepare(
            'INSERT INTO checkout_sessions(
               session_id,public_token,idempotency_key,request_hash,payment_id,
               label,message,memo,created_at,expires_at
             ) VALUES(:id,:token,:ik,:rh,:payment,:label,:message,:memo,:created,:expires)'
        );
        $stmt->execute([
            ':id'=>$s->id,':token'=>$s->publicToken,':ik'=>$key,':rh'=>$hash,':payment'=>$s->paymentId,
            ':label'=>$s->label,':message'=>$s->message,':memo'=>$s->memo,
            ':created'=>$this->fmt($s->createdAt),':expires'=>$this->fmt($s->expiresAt),
        ]);
    }

    public function findById(string $id):?CheckoutSession {
        return $this->one('SELECT * FROM checkout_sessions WHERE session_id=:v LIMIT 1',$id);
    }

    public function findByPublicToken(string $token):?CheckoutSession {
        return $this->one('SELECT * FROM checkout_sessions WHERE public_token=:v LIMIT 1',$token);
    }

    public function findByIdempotencyKey(string $key):?array {
        $stmt=$this->pdo->prepare('SELECT * FROM checkout_sessions WHERE idempotency_key=:v LIMIT 1');
        $stmt->execute([':v'=>$key]);
        $row=$stmt->fetch();
        return is_array($row)?['request_hash'=>(string)$row['request_hash'],'session'=>$this->hydrate($row)]:null;
    }

    private function one(string $sql,string $value):?CheckoutSession {
        $stmt=$this->pdo->prepare($sql);$stmt->execute([':v'=>$value]);
        $row=$stmt->fetch();
        return is_array($row)?$this->hydrate($row):null;
    }

    private function hydrate(array $r):CheckoutSession {
        return new CheckoutSession(
            (string)$r['session_id'],(string)$r['public_token'],(string)$r['payment_id'],
            $r['label']!==null?(string)$r['label']:null,
            $r['message']!==null?(string)$r['message']:null,
            $r['memo']!==null?(string)$r['memo']:null,
            $this->dt((string)$r['created_at']),$this->dt((string)$r['expires_at'])
        );
    }
    private function dt(string $v):DateTimeImmutable{return new DateTimeImmutable($v,new DateTimeZone('UTC'));}
    private function fmt(DateTimeImmutable $v):string{return $v->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);}
}
