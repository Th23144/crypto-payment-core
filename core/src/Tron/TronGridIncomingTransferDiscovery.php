<?php
namespace CryptoPaymentCore\Tron;

use CryptoPaymentCore\Chain\IncomingTransferCandidate;
use CryptoPaymentCore\Chain\IncomingTransferPage;
use CryptoPaymentCore\Chain\IncomingTransferScan;
use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Contracts\IncomingTransferDiscovery;
use CryptoPaymentCore\Http\HttpClientException;

/**
 * TRON watch-only TRC20 history adapter.
 *
 * Queries confirmed, incoming, contract-filtered transfers. It returns
 * unassigned candidates ONLY: no invoice lookup, order mutation, signed
 * transaction, private key, wallet API write or auto-settlement.
 *
 * Every candidate must be verified again via TronGridUsdtVerifier and the
 * Core settlement service after unambiguous invoice correlation.
 */
final class TronGridIncomingTransferDiscovery implements IncomingTransferDiscovery {
    public function __construct(
        private readonly HttpClient $http,
        private readonly TronNetworkConfig $config,
        private readonly string $chainCode
    ) {
        if (!in_array($chainCode, array('TRON', 'TRON_NILE', 'TRON_SHASTA'), true)) {
            throw new \InvalidArgumentException('Unsupported TRON discovery chain.');
        }
    }

    public function scan(IncomingTransferScan $query): IncomingTransferPage {
        if ($query->chainCode !== $this->chainCode || $query->tokenCode !== 'USDT') {
            throw new \InvalidArgumentException('Discovery query does not match configured chain and token.');
        }
        $receiverHex = AddressCodec::normalizeToHex($query->receiverAddress);
        if ($receiverHex === '') {
            throw new \InvalidArgumentException('Invalid TRON receiver address.');
        }
        $receiver = AddressCodec::hexToBase58Check($receiverHex);
        if ($receiver === '') {
            throw new \InvalidArgumentException('Cannot encode TRON receiver.');
        }

        $filters = array(
            'only_confirmed' => 'true',
            'only_to' => 'true',
            'contract_address' => $this->config->tokenContractHex,
            'order_by' => 'block_timestamp,asc',
            'min_timestamp' => (string) $query->sinceMilliseconds,
            'max_timestamp' => (string) $query->untilMilliseconds,
            'limit' => (string) $query->limit,
        );
        if ($query->cursor !== null) {
            $filters['fingerprint'] = $query->cursor;
        }
        $url = $this->config->apiBase . '/v1/accounts/' . rawurlencode($receiver)
            . '/transactions/trc20?' . http_build_query($filters, '', '&', PHP_QUERY_RFC3986);
        $headers = array('Accept' => 'application/json');
        if ($this->config->apiKey !== '') {
            $headers['TRON-PRO-API-KEY'] = $this->config->apiKey;
        }

        try {
            $response = $this->http->get($url, $headers, 20);
        } catch (HttpClientException $e) {
            throw new \RuntimeException('TRON transfer discovery provider unavailable.', 0, $e);
        }
        if ($response->statusCode !== 200) {
            throw new \RuntimeException('TRON transfer discovery provider returned an unsuccessful HTTP status.');
        }
        $payload = json_decode($response->body, true);
        if (!is_array($payload) || ($payload['success'] ?? null) !== true
            || !isset($payload['data']) || !is_array($payload['data'])
            || !array_is_list($payload['data']) || count($payload['data']) > $query->limit) {
            throw new \RuntimeException('Invalid TRON transfer discovery response.');
        }

        $candidates = array();
        foreach ($payload['data'] as $row) {
            if (!is_array($row)) {
                throw new \RuntimeException('Malformed TRON transfer discovery entry.');
            }
            if (strtolower((string) ($row['type'] ?? '')) !== 'transfer') {
                continue;
            }
            $token = $row['token_info'] ?? null;
            if (!is_array($token)) {
                throw new \RuntimeException('Transfer discovery omitted token contract metadata.');
            }
            $contract = AddressCodec::normalizeToHex((string) ($token['address'] ?? ''));
            if ($contract === '') {
                throw new \RuntimeException('Transfer discovery supplied invalid token contract.');
            }
            if (!hash_equals($this->config->tokenContractHex, $contract)) {
                continue; // Provider-side token filtering is not trusted.
            }
            $to = AddressCodec::normalizeToHex((string) ($row['to'] ?? ''));
            $from = AddressCodec::normalizeToHex((string) ($row['from'] ?? ''));
            if ($to === '' || $from === '') {
                throw new \RuntimeException('Invalid transfer participant address.');
            }
            if (!hash_equals($receiverHex, $to)) {
                continue; // Provider-side only_to is not trusted.
            }
            $decimals = $token['decimals'] ?? null;
            if (!is_scalar($decimals) || (string) $decimals !== '6') {
                throw new \RuntimeException('Token decimal mismatch in transfer discovery.');
            }
            $hash = strtolower((string) ($row['transaction_id'] ?? ''));
            $amount = $row['value'] ?? null;
            $ms = $row['block_timestamp'] ?? null;
            if (!preg_match('/^[a-f0-9]{64}$/D', $hash)
                || !is_string($amount) || !preg_match('/^[0-9]+$/D', $amount)
                || preg_match('/^0+$/D', $amount)
                || !(is_int($ms) || (is_string($ms) && preg_match('/^[0-9]+$/D', $ms)))
                || (int) $ms < $query->sinceMilliseconds
                || (int) $ms > $query->untilMilliseconds) {
                throw new \RuntimeException('Invalid transaction hash, amount or block time in transfer discovery.');
            }
            $candidates[] = new IncomingTransferCandidate(
                $this->chainCode, 'USDT', $hash, $from, $to,
                $contract, $amount, (int) $ms
            );
        }

        $meta = $payload['meta'] ?? array();
        if (!is_array($meta)) {
            throw new \RuntimeException('Invalid transfer discovery pagination metadata.');
        }
        $cursor = $meta['fingerprint'] ?? null;
        if ($cursor !== null && (!is_string($cursor) || $cursor === ''
            || strlen($cursor) > 512 || preg_match('/[\x00-\x20\x7f]/', $cursor))) {
            throw new \RuntimeException('Invalid provider pagination fingerprint.');
        }
        if ($cursor !== null && $cursor === $query->cursor) {
            throw new \RuntimeException('Provider returned the same pagination fingerprint.');
        }
        if ($cursor === null && count($payload['data']) === $query->limit) {
            // Never silently skip transfers because a full page lacked a cursor.
            throw new \RuntimeException('Full provider page has no continuation cursor.');
        }
        return new IncomingTransferPage($candidates, $cursor);
    }
}
