<?php
namespace CryptoPaymentRuntime\ReceivingAddress;

use DateTimeImmutable;
use PDO;

final class SqliteReceivingAddressDerivationStore implements ReceivingAddressDerivationStore {
    public function __construct(private readonly PDO $pdo) {}

    public function state(string $chainCode,string $assetCode,string $networkCode):?array {
        $stmt=$this->pdo->prepare(
            'SELECT * FROM receiving_address_derivations
             WHERE chain_code=:c AND asset_code=:a AND network_code=:n LIMIT 1'
        );
        $stmt->execute([
            ':c'=>strtoupper(trim($chainCode)),
            ':a'=>strtoupper(trim($assetCode)),
            ':n'=>trim($networkCode),
        ]);
        $row=$stmt->fetch();
        return is_array($row)?$this->normalize($row):null;
    }

    public function initialize(
        string $chainCode,
        string $assetCode,
        string $networkCode,
        string $descriptorFingerprint,
        DateTimeImmutable $now
    ):array {
        if(!preg_match('/^[a-f0-9]{64}$/',$descriptorFingerprint)) {
            throw new \InvalidArgumentException('Invalid descriptor fingerprint.');
        }
        $stmt=$this->pdo->prepare(
            'INSERT OR IGNORE INTO receiving_address_derivations(
                chain_code,asset_code,network_code,descriptor_fingerprint,next_index,created_at,updated_at
             ) VALUES(:c,:a,:n,:f,0,:t,:t)'
        );
        $stmt->execute([
            ':c'=>strtoupper(trim($chainCode)),':a'=>strtoupper(trim($assetCode)),
            ':n'=>trim($networkCode),':f'=>$descriptorFingerprint,':t'=>$now->format(DATE_ATOM),
        ]);
        return $this->state($chainCode,$assetCode,$networkCode)
            ?? throw new \RuntimeException('Could not initialize receiving-address derivation state.');
    }

    public function advance(
        string $chainCode,
        string $assetCode,
        string $networkCode,
        string $descriptorFingerprint,
        int $expectedIndex,
        int $nextIndex,
        DateTimeImmutable $now
    ):bool {
        if($expectedIndex<0||$nextIndex<=$expectedIndex||$nextIndex>2147483648) {
            throw new \InvalidArgumentException('Invalid receiving-address derivation cursor update.');
        }
        $stmt=$this->pdo->prepare(
            'UPDATE receiving_address_derivations
             SET next_index=:next,updated_at=:t
             WHERE chain_code=:c AND asset_code=:a AND network_code=:n
               AND descriptor_fingerprint=:f AND next_index=:expected'
        );
        $stmt->execute([
            ':next'=>$nextIndex,':t'=>$now->format(DATE_ATOM),
            ':c'=>strtoupper(trim($chainCode)),':a'=>strtoupper(trim($assetCode)),
            ':n'=>trim($networkCode),':f'=>$descriptorFingerprint,':expected'=>$expectedIndex,
        ]);
        return $stmt->rowCount()===1;
    }

    private function normalize(array $row):array {
        return [
            'chain'=>(string)$row['chain_code'],
            'asset'=>(string)$row['asset_code'],
            'network'=>(string)$row['network_code'],
            'descriptor_fingerprint'=>(string)$row['descriptor_fingerprint'],
            'next_index'=>(int)$row['next_index'],
            'created_at'=>(string)$row['created_at'],
            'updated_at'=>(string)$row['updated_at'],
        ];
    }
}
