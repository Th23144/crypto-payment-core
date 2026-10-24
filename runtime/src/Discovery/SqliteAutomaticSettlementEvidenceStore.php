<?php
namespace CryptoPaymentRuntime\Discovery;

use CryptoPaymentCore\Contracts\AutomaticSettlementEvidenceStore;
use PDO;

/**
 * Internal SQLite-only evidence adapter. No client headers or request body are
 * accepted. Every lookup must run within the SAME Core payment lock/transaction.
 * A positive review row alone does not satisfy the Core preflight: all three
 * independent audit rows, scan scope and hash uniqueness are required.
 */
final class SqliteAutomaticSettlementEvidenceStore implements AutomaticSettlementEvidenceStore {
    public function __construct(private readonly PDO $pdo) {}

    public function findByEventId(string $eventId): ?array {
        if(!$this->pdo->inTransaction()) {
            throw new \RuntimeException('Evidence must be read inside a Core settlement lock transaction.');
        }
        $stmt=$this->pdo->prepare(
            "SELECT
              o.event_id,o.chain_code,o.token_code,o.transaction_hash,
              o.receiver_hex,o.sender_hex,o.contract_hex,o.amount_raw,
              o.block_timestamp_ms,o.correlation_status,o.matched_payment_id,
              r.status AS receipt_status,
              r.inspected_payment_id AS receipt_payment_id,
              r.verified_block_time,
              s.status AS solidified_status,
              s.inspected_payment_id AS solidified_payment_id,
              s.solidified_block_number,s.solidified_block_time,
              sc.network_code AS scope_network,sc.chain_code AS scope_chain,
              sc.token_code AS scope_token,sc.contract_hex AS scope_contract,
              sc.receiver_hex AS scope_receiver,sc.provider_base AS scope_provider
             FROM watch_observations o
             JOIN watch_scan_state sc ON sc.scope_id=o.scope_id
             JOIN watch_receipt_reviews r ON r.event_id=o.event_id
             JOIN watch_solidified_reviews s ON s.event_id=o.event_id
             WHERE o.event_id=:id LIMIT 1"
        );
        $stmt->execute(array(':id'=>$eventId));
        $row=$stmt->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row))return null;
        // Reject wrong or drifted scope. This first integration explicitly
        // supports only mainnet USDT via vetted TronGrid provider.
        if((string)$row['scope_chain']!=='TRON'
            ||(string)$row['scope_token']!=='USDT'
            ||(string)$row['scope_network']!=='mainnet'
            ||(string)$row['scope_provider']!=='https://api.trongrid.io'
            ||!hash_equals((string)$row['receiver_hex'],(string)$row['scope_receiver'])
            ||!hash_equals((string)$row['contract_hex'],(string)$row['scope_contract'])) {
            return null;
        }
        $collision=$this->pdo->prepare(
            'SELECT COUNT(*) FROM watch_observations
             WHERE chain_code=:chain AND lower(transaction_hash)=:hash'
        );
        $collision->execute(array(
            ':chain'=>(string)$row['chain_code'],
            ':hash'=>strtolower((string)$row['transaction_hash'])
        ));
        if((int)$collision->fetchColumn()!==1)return null;
        return $row;
    }
}
