<?php
namespace CryptoPaymentRuntime\Discovery;

use CryptoPaymentCore\Chain\IncomingTransferCandidate;
use CryptoPaymentCore\Contracts\AssetRegistry;
use CryptoPaymentCore\Contracts\ExclusiveAddressCorrelator;
use CryptoPaymentCore\Support\DecimalInteger;
use CryptoPaymentCore\Tron\AddressCodec;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Read-only correlation of an untrusted provider transfer candidate with an
 * exclusively allocated headless payment receiving address.
 *
 * Even a unique result is ONLY a candidate for independent chain verification:
 * this class never calls submit(), touches Woo or claims a ledger transaction.
 * Reused/direct/ambiguous addresses always require human investigation.
 */
final class SqliteIncomingTransferCorrelator implements ExclusiveAddressCorrelator {
    public function __construct(private readonly PDO $pdo, private readonly AssetRegistry $assets) {}

    /**
     * @return array{status:string,reason:string,payment_id:?string,invoice_id:?string,transaction_hash:string}
     */
    public function correlate(IncomingTransferCandidate $candidate): array {
        $reject = function (string $status, string $reason) use ($candidate): array {
            return array(
                'status'=>$status, 'reason'=>$reason,
                'payment_id'=>null, 'invoice_id'=>null,
                'transaction_hash'=>$candidate->transactionHash,
            );
        };
        // The headless runtime only configures TRON/mainnet:USDT right now.
        // Nile/Shasta production asset configs must be introduced separately.
        if ($candidate->chainCode !== 'TRON' || $candidate->tokenCode !== 'USDT') {
            return $reject('manual_review','asset_or_network_not_enabled');
        }
        $asset = $this->assets->find($candidate->chainCode, $candidate->tokenCode);
        if ($asset === null || $asset->networkCode() !== 'mainnet' || $asset->decimals() !== 6) {
            return $reject('manual_review','asset_configuration_unavailable');
        }
        $expectedContract = AddressCodec::normalizeToHex((string)$asset->contractIdentifier());
        $observedContract = AddressCodec::normalizeToHex($candidate->tokenContractHex);
        $receiver = AddressCodec::normalizeToHex($candidate->toAddress);
        $sender = AddressCodec::normalizeToHex($candidate->fromAddress);
        $hash = strtolower($candidate->transactionHash);
        if ($expectedContract === '' || $observedContract === ''
            || !hash_equals($expectedContract, $observedContract)
            || $receiver === '' || $sender === ''
            || !preg_match('/^[a-f0-9]{64}$/D', $hash)
            || !preg_match('/^[0-9]+$/D', $candidate->amountRaw)
            || preg_match('/^0+$/D', $candidate->amountRaw)
            || $candidate->blockTimestampMilliseconds <= 0) {
            return $reject('manual_review','untrusted_transfer_fields');
        }

        // A used tx hash is never a new payment candidate, even if it was
        // already claimed by the same payment. Replay belongs to settlement.
        $known = $this->pdo->prepare(
            'SELECT 1 FROM transactions WHERE chain_code=:chain AND lower(tx_hash)=:hash LIMIT 1'
        );
        $known->execute(array(':chain'=>$candidate->chainCode,':hash'=>$hash));
        if ($known->fetchColumn() !== false) {
            return $reject('already_claimed','transaction_already_in_ledger');
        }

        $assigned = $this->pdo->prepare(
            'SELECT status,assigned_payment_id FROM receiving_addresses
             WHERE chain_code=:chain AND asset_code=:asset AND network_code=:network
               AND lower(address)=:receiver LIMIT 2'
        );
        $assigned->execute(array(
            ':chain'=>$candidate->chainCode, ':asset'=>$candidate->tokenCode,
            ':network'=>$asset->networkCode(), ':receiver'=>$receiver
        ));
        $allocations = $assigned->fetchAll(PDO::FETCH_ASSOC);
        if (count($allocations) !== 1 || (string)$allocations[0]['status'] !== 'assigned'
            || empty($allocations[0]['assigned_payment_id'])) {
            return $reject('manual_review','missing_exclusive_address_assignment');
        }
        $allocatedPaymentId = (string)$allocations[0]['assigned_payment_id'];

        // Do NOT merely trust the allocation row. Explicit-address orders may
        // coexist on the SAME wallet. Scan historic orders for canonical alias
        // collisions as well; amount equality is never used for attribution.
        $payments = $this->pdo->prepare(
            'SELECT payment_id,invoice_id,receiver_address,asset_fingerprint,
                    created_at,expires_at,status,expected_amount_raw,paid_amount_raw,
                    allow_partial,accept_late_payment,grace_period_seconds
             FROM payments WHERE chain_code=:chain AND token_code=:token'
        );
        $payments->execute(array(':chain'=>$candidate->chainCode,':token'=>$candidate->tokenCode));
        $matches = array();
        $inspected = 0;
        while (($row = $payments->fetch(PDO::FETCH_ASSOC)) !== false) {
            // Bounding large historical scans is fail-closed, never "first hit wins".
            $inspected++;
            if ($inspected > 100000) {
                return $reject('manual_review','historical_address_scan_limit');
            }
            if (AddressCodec::normalizeToHex((string)$row['receiver_address']) === $receiver) {
                $matches[] = $row;
                if (count($matches) > 1) {
                    return $reject('manual_review','shared_or_reused_receiving_address');
                }
            }
        }
        if (count($matches) !== 1 || (string)$matches[0]['payment_id'] !== $allocatedPaymentId) {
            return $reject('manual_review','address_assignment_payment_mismatch');
        }
        $payment = $matches[0];

        if (!in_array((string)$payment['status'], array('waiting_payment','expired'), true)
            || $payment['paid_amount_raw'] !== null
            || (int)$payment['allow_partial'] !== 0
            || (int)$payment['accept_late_payment'] !== 0
            || (int)$payment['grace_period_seconds'] !== 0) {
            return $reject('manual_review','invoice_state_or_policy_requires_review');
        }
        $fingerprint = (string)($payment['asset_fingerprint'] ?? '');
        if ($fingerprint === '' || !hash_equals($fingerprint, $asset->fingerprint())) {
            return $reject('manual_review','invoice_asset_fingerprint_mismatch');
        }
        $expectedRaw = (string)$payment['expected_amount_raw'];
        if (!preg_match('/^[0-9]+$/D', $expectedRaw)
            || preg_match('/^0+$/D', $expectedRaw)
            || DecimalInteger::compare($candidate->amountRaw, $expectedRaw) < 0) {
            return $reject('manual_review','amount_below_invoice');
        }
        try {
            $start = new DateTimeImmutable((string)$payment['created_at'], new DateTimeZone('UTC'));
            $expiry = isset($payment['expires_at']) && $payment['expires_at'] !== ''
                ? new DateTimeImmutable((string)$payment['expires_at'], new DateTimeZone('UTC'))
                : null;
            if ($expiry === null) {
                return $reject('manual_review','invoice_expiry_missing');
            }
            $block = (new DateTimeImmutable('@'.intdiv($candidate->blockTimestampMilliseconds,1000)))
                ->setTimezone(new DateTimeZone('UTC'));
            if ($block < $start || $block > $expiry) {
                return $reject('manual_review','transfer_outside_invoice_window');
            }
        } catch (\Throwable $e) {
            return $reject('manual_review','invalid_invoice_timestamps');
        }
        return array(
            'status'=>'matched_pending_verification',
            'reason'=>'exclusive_inventory_receiver_and_invoice_window',
            'payment_id'=>(string)$payment['payment_id'],
            'invoice_id'=>(string)$payment['invoice_id'],
            'transaction_hash'=>$hash
        );
    }

    /**
     * Page-level ambiguity guard: multiple provider entries with one tx hash
     * must not be correlated separately to different invoice payments.
     *
     * @param IncomingTransferCandidate[] $candidates
     * @return array<int,array>
     */
    public function correlatePage(array $candidates): array {
        $counts = array();
        foreach ($candidates as $candidate) {
            if (!$candidate instanceof IncomingTransferCandidate) {
                throw new \InvalidArgumentException('Invalid discovery page candidate.');
            }
            $key = $candidate->chainCode.'|'.strtolower($candidate->transactionHash);
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
        $results = array();
        foreach ($candidates as $candidate) {
            $key = $candidate->chainCode.'|'.strtolower($candidate->transactionHash);
            if ($counts[$key] !== 1) {
                $results[] = array(
                    'status'=>'manual_review', 'reason'=>'multiple_transfer_events_same_transaction',
                    'payment_id'=>null, 'invoice_id'=>null,
                    'transaction_hash'=>$candidate->transactionHash,
                );
                continue;
            }
            $results[] = $this->correlate($candidate);
        }
        return $results;
    }
}
