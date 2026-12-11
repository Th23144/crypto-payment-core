<?php
/**
 * Opt-in TRON watch-only history scan. No WordPress, wallet or database write.
 *
 * CPC_DISCOVERY_NETWORK=nile CPC_DISCOVERY_RECEIVER=T... \
 * CPC_WATCH_ONLY_ACK=READ_ONLY php runtime/bin/discover-tron-transfers.php \
 * 2026-10-23T00:00:00Z 2026-10-23T01:00:00Z [fingerprint]
 *
 * Always read and paginate within ONE unchanged UTC scan window; never treat
 * the returned candidates as confirmed payment without invoice correlation
 * and the separate Core transaction verifier.
 */
require_once dirname(__DIR__) . '/autoload.php';

use CryptoPaymentCore\Chain\IncomingTransferScan;
use CryptoPaymentCore\Tron\TronGridIncomingTransferDiscovery;
use CryptoPaymentCore\Tron\TronNetworkConfig;
use CryptoPaymentRuntime\Http\StreamHttpClient;

try {
    if (PHP_SAPI !== 'cli' || getenv('CPC_WATCH_ONLY_ACK') !== 'READ_ONLY') {
        throw new \RuntimeException('Explicit CPC_WATCH_ONLY_ACK=READ_ONLY is required.');
    }
    $network = strtolower(trim((string) (getenv('CPC_DISCOVERY_NETWORK') ?: '')));
    $networks = array(
        'mainnet' => array('TRON', 'https://api.trongrid.io', 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t'),
        'nile' => array('TRON_NILE', 'https://nile.trongrid.io', 'TXYZopYRdj2D9XRtbG411XZZ3kM5VkAeBf'),
        'shasta' => array('TRON_SHASTA', 'https://api.shasta.trongrid.io', ''),
    );
    if (!isset($networks[$network])) {
        throw new \RuntimeException('CPC_DISCOVERY_NETWORK must be explicit: mainnet, nile or shasta.');
    }
    [$chain, $api, $defaultContract] = $networks[$network];
    $receiver = trim((string) (getenv('CPC_DISCOVERY_RECEIVER') ?: ''));
    $contract = trim((string) (getenv('CPC_DISCOVERY_CONTRACT') ?: $defaultContract));
    $apiKey = trim((string) (getenv('CPC_DISCOVERY_API_KEY') ?: ''));
    if ($receiver === '' || $contract === '') {
        throw new \RuntimeException('A public receiver and network token contract are required.');
    }
    // Fixed first-party origins only for this limited CLI. Alternate/custom
    // provider configuration belongs to an independently reviewed adapter.
    $start = (string) ($argv[1] ?? '');
    $end = (string) ($argv[2] ?? '');
    $cursor = isset($argv[3]) ? (string) $argv[3] : null;
    $parse = static function (string $text): int {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $text)) {
            throw new \RuntimeException('Scan bounds must be exact UTC ISO-8601 seconds ending in Z.');
        }
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $text, new \DateTimeZone('UTC'));
        if (!$dt || $dt->format('Y-m-d\TH:i:s\Z') !== $text) {
            throw new \RuntimeException('Invalid UTC scan timestamp.');
        }
        return $dt->getTimestamp() * 1000;
    };
    $since = $parse($start);
    $until = $parse($end);
    if ($until < $since || $until - $since > 86400000) {
        throw new \RuntimeException('A read-only scan must cover at most 24 hours.');
    }
    $query = new IncomingTransferScan($chain, 'USDT', $receiver, $since, $until, 100, $cursor);
    $source = new TronGridIncomingTransferDiscovery(
        new StreamHttpClient(),
        new TronNetworkConfig($api, $contract, $apiKey),
        $chain
    );
    $page = $source->scan($query);
    $candidates = array();
    foreach ($page->candidates as $candidate) {
        $candidates[] = array(
            'chain' => $candidate->chainCode,
            'token' => $candidate->tokenCode,
            'transaction_hash' => $candidate->transactionHash,
            'receiver_hex' => $candidate->toAddress,
            'sender_hex' => $candidate->fromAddress,
            'contract_hex' => $candidate->tokenContractHex,
            'amount_raw' => $candidate->amountRaw,
            'block_timestamp_ms' => $candidate->blockTimestampMilliseconds,
            'status' => 'UNASSIGNED_CANDIDATE_NOT_PAYMENT_PROOF',
        );
    }
    echo json_encode(array(
        'mode' => 'READ_ONLY',
        'network' => $network,
        'scan_start_utc' => $start,
        'scan_end_utc' => $end,
        'candidates' => $candidates,
        'next_cursor' => $page->nextCursor,
        'settlement_executed' => false,
        'wallet_write_executed' => false,
    ), JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
} catch (\Throwable $e) {
    fwrite(STDERR, 'Watch-only TRON discovery failed closed: ' . $e->getMessage() . "\n");
    exit(2);
}
