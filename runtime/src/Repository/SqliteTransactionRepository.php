<?php
namespace CryptoPaymentRuntime\Repository;

use CryptoPaymentCore\Contracts\TransactionRepository;
use CryptoPaymentCore\Domain\Exception\TransactionConflict;
use CryptoPaymentCore\Domain\Payment\TokenAmount;
use CryptoPaymentCore\Domain\Transaction\Transaction;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;

final class SqliteTransactionRepository implements TransactionRepository {
    public function __construct(private readonly PDO $pdo) {}

    public function findByChainAndHash(string $chainCode, string $hash): ?Transaction {
        $stmt = $this->pdo->prepare('SELECT * FROM transactions WHERE chain_code=:c AND tx_hash=:h LIMIT 1');
        $stmt->execute([':c'=>strtoupper($chainCode), ':h'=>strtolower($hash)]);
        $r = $stmt->fetch();
        return is_array($r) ? $this->hydrate($r) : null;
    }

    public function claim(Transaction $t): void {
        $existing = $this->findByChainAndHash($t->chainCode(), $t->hash());
        if ($existing !== null) {
            if ($existing->paymentId() !== $t->paymentId()) throw new TransactionConflict($existing->paymentId());
            return;
        }
        try {
            $stmt = $this->pdo->prepare('INSERT INTO transactions(chain_code,tx_hash,payment_id,invoice_id,token_code,token_decimals,amount_raw,from_address,to_address,block_number,block_time,provider_payload_json,created_at) VALUES(:c,:h,:p,:i,:tc,:td,:a,:f,:to,:bn,:bt,:pp,:ca)');
            $stmt->execute([
                ':c'=>strtoupper($t->chainCode()), ':h'=>strtolower($t->hash()), ':p'=>$t->paymentId(), ':i'=>$t->invoiceId(),
                ':tc'=>$t->tokenCode(), ':td'=>$t->amount()->decimals(), ':a'=>$t->amount()->raw(), ':f'=>$t->fromAddress(), ':to'=>$t->toAddress(),
                ':bn'=>$t->blockNumber(), ':bt'=>$t->blockTime()?->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),
                ':pp'=>json_encode($t->providerPayload(), JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE) ?: '{}',
                ':ca'=>$t->createdAt()->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),
            ]);
        } catch (PDOException $e) {
            $winner = $this->findByChainAndHash($t->chainCode(), $t->hash());
            if ($winner !== null && $winner->paymentId() !== $t->paymentId()) throw new TransactionConflict($winner->paymentId());
            throw $e;
        }
    }

    private function hydrate(array $r): Transaction {
        return new Transaction(
            (string)$r['payment_id'], (string)$r['invoice_id'], (string)$r['chain_code'], (string)$r['tx_hash'],
            new TokenAmount((string)$r['token_code'], (string)$r['amount_raw'], (int)$r['token_decimals']),
            (string)$r['from_address'], (string)$r['to_address'], $r['block_number'] !== null ? (int)$r['block_number'] : null,
            $r['block_time'] ? new DateTimeImmutable((string)$r['block_time'], new DateTimeZone('UTC')) : null,
            json_decode((string)$r['provider_payload_json'], true) ?: [],
            new DateTimeImmutable((string)$r['created_at'], new DateTimeZone('UTC'))
        );
    }
}
