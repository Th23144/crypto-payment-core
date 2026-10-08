<?php
namespace CryptoPaymentRuntime\ReceivingAddress;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use CryptoPaymentCore\Contracts\AssetRegistry;

final class SqliteReceivingAddressStore implements ReceivingAddressStore {
    public function __construct(private readonly PDO $pdo, private readonly ?AssetRegistry $assets=null) {}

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
        $address=$this->canonicalAddress($chainCode,$assetCode,$networkCode,$address);
        $label=$label!==null ? trim($label) : null;

        $existing=$this->findExact($chainCode,$assetCode,$networkCode,$address);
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

    public function reserve(string $chainCode,string $assetCode,string $networkCode,string $paymentId,DateTimeImmutable $now):?array {
        $existing=$this->findByPaymentId($paymentId);
        if($existing!==null)return $existing;

        $stmt=$this->pdo->prepare(
            "UPDATE receiving_addresses
             SET status='assigned', assigned_payment_id=:p, assigned_at=:t
             WHERE address_id=(
               SELECT address_id FROM receiving_addresses
               WHERE chain_code=:c AND asset_code=:a AND network_code=:n AND status='available'
               ORDER BY created_at ASC, address_id ASC
               LIMIT 1
             )
             AND status='available'"
        );
        $stmt->execute([
            ':p'=>$paymentId,':t'=>$this->fmt($now),
            ':c'=>strtoupper(trim($chainCode)),':a'=>strtoupper(trim($assetCode)),':n'=>trim($networkCode),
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

    public function registerMany(
        string $chainCode,
        string $assetCode,
        string $networkCode,
        array $entries,
        DateTimeImmutable $now
    ):array {
        $chainCode=strtoupper(trim($chainCode));
        $assetCode=strtoupper(trim($assetCode));
        $networkCode=trim($networkCode);
        if(count($entries)>1000)throw new \InvalidArgumentException('Bulk receiving-address import is limited to 1000 entries.');

        $created=0;$existing=0;$rows=[];
        $ownsTransaction=!$this->pdo->inTransaction();
        if($ownsTransaction)$this->pdo->beginTransaction();
        try {
            $insert=$this->pdo->prepare(
                'INSERT OR IGNORE INTO receiving_addresses(address_id,chain_code,asset_code,network_code,address,label,status,created_at)
                 VALUES(:id,:c,:a,:n,:r,:l,\'available\',:t)'
            );
            foreach($entries as $entry) {
                $address=$this->canonicalAddress($chainCode,$assetCode,$networkCode,(string)($entry['address']??''));
                $label=array_key_exists('label',$entry)&&$entry['label']!==null?trim((string)$entry['label']):null;
                $insert->execute([
                    ':id'=>'addr_'.bin2hex(random_bytes(12)),':c'=>$chainCode,':a'=>$assetCode,':n'=>$networkCode,
                    ':r'=>$address,':l'=>$label,':t'=>$this->fmt($now),
                ]);
                if($insert->rowCount()===1)$created++;else$existing++;
                $row=$this->findExact($chainCode,$assetCode,$networkCode,$address);
                if($row===null)throw new \RuntimeException('Receiving address bulk import failed.');
                $rows[]=$row;
            }
            if($ownsTransaction)$this->pdo->commit();
        } catch(\Throwable $e) {
            if($ownsTransaction&&$this->pdo->inTransaction())$this->pdo->rollBack();
            throw $e;
        }
        return ['created'=>$created,'existing'=>$existing,'rows'=>$rows];
    }

    public function counts(string $chainCode,string $assetCode,?string $networkCode=null):array {
        $counts=['available'=>0,'assigned'=>0,'retired'=>0,'total'=>0];
        $sql='SELECT status,COUNT(*) AS count FROM receiving_addresses
              WHERE chain_code=:c AND asset_code=:a';
        $params=[':c'=>strtoupper(trim($chainCode)),':a'=>strtoupper(trim($assetCode))];
        if($networkCode!==null) {
            $sql.=' AND network_code=:n';
            $params[':n']=trim($networkCode);
        }
        $sql.=' GROUP BY status';
        $stmt=$this->pdo->prepare($sql);
        $stmt->execute($params);
        foreach($stmt->fetchAll()?:[] as $row) {
            $status=(string)$row['status'];$count=(int)$row['count'];
            if(array_key_exists($status,$counts))$counts[$status]=$count;
            $counts['total']+=$count;
        }
        return $counts;
    }

    public function summaries():array {
        $stmt=$this->pdo->query(
            "SELECT chain_code,asset_code,network_code,
                    SUM(CASE WHEN status='available' THEN 1 ELSE 0 END) AS available,
                    SUM(CASE WHEN status='assigned' THEN 1 ELSE 0 END) AS assigned,
                    SUM(CASE WHEN status='retired' THEN 1 ELSE 0 END) AS retired,
                    COUNT(*) AS total
             FROM receiving_addresses
             GROUP BY chain_code,asset_code,network_code
             ORDER BY chain_code ASC,asset_code ASC,network_code ASC"
        );
        $out=[];
        foreach($stmt->fetchAll()?:[] as $row) {
            $out[]=[
                'chain'=>(string)$row['chain_code'],'asset'=>(string)$row['asset_code'],'network'=>(string)$row['network_code'],
                'available'=>(int)$row['available'],'assigned'=>(int)$row['assigned'],'retired'=>(int)$row['retired'],'total'=>(int)$row['total'],
            ];
        }
        return $out;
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

    private function canonicalAddress(string $chain,string $asset,string $network,string $address):string {
        $address=trim($address);
        if ($this->assets===null) return $address;
        $definition=$this->assets->find($chain,$asset);
        if($definition===null || $definition->networkCode()!==$network) {
            throw new \InvalidArgumentException('Receiving-address network/asset is not configured.');
        }
        $canonical=$this->assets->normalizeReceiver($definition,$address);
        if($canonical==='')throw new \InvalidArgumentException('Invalid receiving address.');
        return $canonical;
    }

    /**
     * Normalize historical addresses before the first payment allocation.
     * Never merge duplicate assigned/retired histories: fail closed instead.
     */
    public function ensureCanonicalInventory():void {
        if($this->assets===null)throw new \LogicException('Asset registry is required for inventory normalization.');
        foreach($this->assets->all() as $asset) {
            $fingerprint='receiver-v1:'.$asset->fingerprint();
            $query=$this->pdo->prepare('SELECT 1 FROM receiving_address_normalization_state WHERE asset_fingerprint=:f LIMIT 1');
            $query->execute([':f'=>$fingerprint]);
            if($query->fetchColumn()!==false)continue;

            $this->pdo->exec('BEGIN IMMEDIATE');
            try {
                $query->execute([':f'=>$fingerprint]);
                if($query->fetchColumn()===false) {
                    $rows=$this->pdo->prepare('SELECT address_id,address FROM receiving_addresses WHERE chain_code=:c AND asset_code=:a AND network_code=:n');
                    $rows->execute([':c'=>$asset->chainCode(),':a'=>$asset->assetCode(),':n'=>$asset->networkCode()]);
                    $changes=[];$seen=[];
                    foreach($rows->fetchAll() as $row) {
                        $canonical=$this->assets->normalizeReceiver($asset,(string)$row['address']);
                        if($canonical==='')throw new \RuntimeException('Legacy inventory contains an invalid receiver; manual remediation required.');
                        if(isset($seen[$canonical])) {
                            throw new \RuntimeException('Legacy inventory contains duplicate canonical receivers; manual remediation required without recycling assigned addresses.');
                        }
                        $seen[$canonical]=true;
                        if($canonical!==(string)$row['address'])$changes[]=['id'=>$row['address_id'],'address'=>$canonical];
                    }
                    $update=$this->pdo->prepare('UPDATE receiving_addresses SET address=:a WHERE address_id=:id');
                    foreach($changes as $row)$update->execute([':a'=>$row['address'],':id'=>$row['id']]);
                    $insert=$this->pdo->prepare('INSERT INTO receiving_address_normalization_state(asset_fingerprint,normalized_at) VALUES(:f,:t)');
                    $insert->execute([':f'=>$fingerprint,':t'=>(new DateTimeImmutable('now',new DateTimeZone('UTC')))->format(DATE_ATOM)]);
                }
                $this->pdo->exec('COMMIT');
            } catch(\Throwable $e) {
                if($this->pdo->inTransaction())$this->pdo->exec('ROLLBACK');
                throw $e;
            }
        }
    }

    private function findExact(string $chain,string $asset,string $network,string $address):?array {
        $stmt=$this->pdo->prepare(
            'SELECT * FROM receiving_addresses WHERE chain_code=:c AND asset_code=:a AND network_code=:n AND address=:r LIMIT 1'
        );
        $stmt->execute([':c'=>$chain,':a'=>$asset,':n'=>$network,':r'=>$address]);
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
