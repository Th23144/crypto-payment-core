<?php
namespace CryptoPaymentRuntime\ReceivingAddress;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

final class SqliteReceivingAddressStore implements ReceivingAddressStore {
    public function __construct(private readonly PDO $pdo) {}

    public function register(
        string $chainCode,
        string $assetCode,
        string $networkCode,
        string $address,
        ?string $label,
        DateTimeImmutable $now
    ): array {
        $chainCode=strtoupper(trim($chainCode));
        $assetCode=strtoupper(trim($assetCode));
        $networkCode=trim($networkCode);
        $address=trim($address);
        $label=$label!==null ? trim($label) : null;

        $existing=$this->findExact($chainCode,$assetCode,$address);
        if($existing!==null)return $existing;

        $id='addr_'.bin2hex(random_bytes(12));
        $stmt=$this->pdo->prepare(
            'INSERT INTO receiving_addresses(address_id,chain_code,asset_code,network_code,address,label,status,created_at)
             VALUES(:id,:c,:a,:n,:r,:l,\'available\',:t)'
        );
        $stmt->execute([
            ':id'=>$id,':c'=>$chainCode,':a'=>$assetCode,':n'=>$networkCode,
            ':r'=>$address,':l'=>$label,':t'=>$this->fmt($now),
        ]);
        return $this->byId($id) ?? throw new \RuntimeException('Receiving address registration failed.');
    }

    public function reserve(string $chainCode,string $assetCode,string $paymentId,DateTimeImmutable $now):?array {
        $existing=$this->findByPaymentId($paymentId);
        if($existing!==null)return $existing;

        $stmt=$this->pdo->prepare(
            "UPDATE receiving_addresses
             SET status='assigned', assigned_payment_id=:p, assigned_at=:t
             WHERE address_id=(
               SELECT address_id FROM receiving_addresses
               WHERE chain_code=:c AND asset_code=:a AND status='available'
               ORDER BY created_at ASC, address_id ASC
               LIMIT 1
             )
             AND status='available'"
        );
        $stmt->execute([
            ':p'=>$paymentId,':t'=>$this->fmt($now),
            ':c'=>strtoupper(trim($chainCode)),':a'=>strtoupper(trim($assetCode)),
        ]);
        if($stmt->rowCount()!==1)return null;
        return $this->findByPaymentId($paymentId);
    }

    public function findByPaymentId(string $paymentId):?array {
        $stmt=$this->pdo->prepare('SELECT * FROM receiving_addresses WHERE assigned_payment_id=:p LIMIT 1');
        $stmt->execute([':p'=>$paymentId]);
        $row=$stmt->fetch();
        return is_array($row)?$this->normalize($row):null;
    }

    public function all(int $limit=500):array {
        $limit=max(1,min(5000,$limit));
        $stmt=$this->pdo->prepare('SELECT * FROM receiving_addresses ORDER BY created_at ASC, address_id ASC LIMIT :l');
        $stmt->bindValue(':l',$limit,PDO::PARAM_INT);
        $stmt->execute();
        return array_map(fn(array $r):array=>$this->normalize($r),$stmt->fetchAll()?:array());
    }

    public function retire(string $addressId,DateTimeImmutable $now):bool {
        $stmt=$this->pdo->prepare(
            "UPDATE receiving_addresses
             SET status='retired', retired_at=:t
             WHERE address_id=:id AND status='available'"
        );
        $stmt->execute([':t'=>$this->fmt($now),':id'=>$addressId]);
        return $stmt->rowCount()===1;
    }

    private function findExact(string $chain,string $asset,string $address):?array {
        $stmt=$this->pdo->prepare(
            'SELECT * FROM receiving_addresses WHERE chain_code=:c AND asset_code=:a AND address=:r LIMIT 1'
        );
        $stmt->execute([':c'=>$chain,':a'=>$asset,':r'=>$address]);
        $row=$stmt->fetch();
        return is_array($row)?$this->normalize($row):null;
    }

    private function byId(string $id):?array {
        $stmt=$this->pdo->prepare('SELECT * FROM receiving_addresses WHERE address_id=:id LIMIT 1');
        $stmt->execute([':id'=>$id]);
        $row=$stmt->fetch();
        return is_array($row)?$this->normalize($row):null;
    }

    private function normalize(array $row):array {
        return [
            'id'=>(string)$row['address_id'],
            'chain'=>(string)$row['chain_code'],
            'asset'=>(string)$row['asset_code'],
            'network'=>(string)$row['network_code'],
            'address'=>(string)$row['address'],
            'label'=>$row['label']!==null?(string)$row['label']:null,
            'status'=>(string)$row['status'],
            'assigned_payment_id'=>$row['assigned_payment_id']!==null?(string)$row['assigned_payment_id']:null,
            'created_at'=>(string)$row['created_at'],
            'assigned_at'=>$row['assigned_at']!==null?(string)$row['assigned_at']:null,
            'retired_at'=>$row['retired_at']!==null?(string)$row['retired_at']:null,
        ];
    }

    private function fmt(DateTimeImmutable $dt):string {
        return $dt->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);
    }
}
