<?php
namespace CryptoPaymentCore\Tron;

use CryptoPaymentCore\Chain\ChainVerifier;
use CryptoPaymentCore\Chain\VerificationRequest;
use CryptoPaymentCore\Chain\VerificationResult;
use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Http\HttpClientException;
use CryptoPaymentCore\Support\DecimalInteger;
use CryptoPaymentCore\Token\UsdtAmount;

final class TronGridUsdtVerifier implements ChainVerifier {
    private const TRANSFER_TOPIC = 'ddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';

    public function __construct(
        private readonly HttpClient $http,
        private readonly TronNetworkConfig $config
    ) {}

    public function verify(VerificationRequest $request): VerificationResult {
        $receiverHex = AddressCodec::normalizeToHex($request->receiverAddress);
        if ($receiverHex === '') {
            return $this->result(array('ok' => false, 'code' => 'config_receiver_invalid', 'message' => 'The store receiver address is not a valid TRON address. Please contact support.'));
        }

        $url = $this->config->apiBase . '/v1/transactions/' . rawurlencode($request->transactionHash) . '/events?only_confirmed=true';
        $headers = array('Accept' => 'application/json');
        if ($this->config->apiKey !== '') {
            $headers['TRON-PRO-API-KEY'] = $this->config->apiKey;
        }

        try {
            $response = $this->http->get($url, $headers, 20);
        } catch (HttpClientException $e) {
            return $this->result(array('ok' => false, 'code' => 'tron_api_error', 'message' => 'Could not connect to the TRON verification API. Please wait a few minutes and try again. Details: ' . $e->getMessage()));
        }

        $data = json_decode($response->body, true);
        if ($response->statusCode < 200 || $response->statusCode >= 300 || !is_array($data)) {
            return $this->result(array('ok' => false, 'code' => 'tron_api_invalid_response', 'message' => 'The TRON verification API did not return a valid response. Please wait a few minutes and try again.'));
        }

        if (empty($data['data']) || !is_array($data['data'])) {
            return $this->verifyFromTransactionInfo($request, $receiverHex);
        }

        return $this->verifyEvents($request, $receiverHex, $data['data']);
    }

    private function verifyEvents(VerificationRequest $request, string $receiverHex, array $events): VerificationResult {
        $sawTransfer = false;
        $sawUsdtTransfer = false;
        $sawReceiverMatch = false;
        $lastToAddress = '';
        $lastFromAddress = '';
        $lastAmountRaw = '';

        foreach ($events as $event) {
            if (strtolower((string) ($event['event_name'] ?? '')) !== 'transfer') {
                continue;
            }
            $sawTransfer = true;

            $contract = AddressCodec::normalizeToHex((string) ($event['contract_address'] ?? ''));
            if ($contract === '' || strtolower($contract) !== $this->config->tokenContractHex) {
                continue;
            }
            $sawUsdtTransfer = true;

            $eventResult = isset($event['result']) && is_array($event['result']) ? $event['result'] : array();
            $toRaw = (string) ($eventResult['to'] ?? $eventResult['_to'] ?? $eventResult['1'] ?? '');
            $fromRaw = (string) ($eventResult['from'] ?? $eventResult['_from'] ?? $eventResult['0'] ?? '');
            $valueRaw = (string) ($eventResult['value'] ?? $eventResult['_value'] ?? $eventResult['2'] ?? '');

            $toHex = AddressCodec::normalizeToHex($toRaw);
            $lastToAddress = AddressCodec::formatForDisplay($toRaw);
            $lastFromAddress = AddressCodec::formatForDisplay($fromRaw);
            if ($toHex === '' || strtolower($toHex) !== strtolower($receiverHex)) {
                continue;
            }
            $sawReceiverMatch = true;

            // Reject malformed provider data rather than silently stripping
            // signs, decimal points or exponent notation into a different sum.
            // TRC20 raw amounts are unsigned base-10 integer units.
            $lastAmountRaw = $valueRaw;
            if (!preg_match('/^[0-9]+$/D', $valueRaw)) {
                return $this->result(array('ok' => false, 'code' => 'amount_parse_failed', 'message' => 'A USDT transfer to the store address was found, but its amount could not be parsed. Please contact support.'));
            }

            [$blockTimestamp, $blockTime] = $this->blockTime(isset($event['block_timestamp']) ? (int) $event['block_timestamp'] : 0);
            // No verified timestamp means invoice-age validation cannot be made.
            // Do not accept a provider event with missing/invalid block time.
            if ($blockTimestamp <= 0) {
                return $this->result(array('ok' => false, 'code' => 'block_time_missing', 'message' => 'The confirmed token event has no valid block timestamp; payment cannot be verified safely.'));
            }
            if ($this->isTooOld($request->invoiceCreatedAtUtc, $blockTimestamp)) {
                return $this->result(array('ok' => false, 'code' => 'old_transaction', 'message' => 'This is a USDT-TRC20 transfer to the correct store address, but it happened before this invoice was created. Old transactions cannot be reused for new orders. Detected time: ' . $blockTime . ' UTC.'));
            }

            if (DecimalInteger::compare($valueRaw, $request->expectedAmountRaw) < 0) {
                return $this->result(array('ok' => false, 'code' => 'amount_too_low', 'message' => 'This is a USDT-TRC20 transfer to the correct store address, but the amount is lower than this invoice. Paid ' . UsdtAmount::rawToDecimal($valueRaw) . ' USDT, expected at least ' . UsdtAmount::rawToDecimal($request->expectedAmountRaw) . ' USDT.'));
            }

            return $this->result(array(
                'ok' => true,
                'from_address' => $fromRaw,
                'to_address' => $toRaw,
                'amount_raw' => $valueRaw,
                'block_number' => isset($event['block_number']) ? (int) $event['block_number'] : null,
                'block_timestamp' => $blockTime,
                'raw_response' => $event,
            ));
        }

        if (!$sawTransfer) {
            return $this->result(array('ok' => false, 'code' => 'no_transfer_event', 'message' => 'This transaction exists, but it does not contain a standard token Transfer event. It cannot be used as a USDT payment proof.'));
        }
        if (!$sawUsdtTransfer) {
            return $this->result(array('ok' => false, 'code' => 'wrong_token', 'message' => 'This transaction contains a token transfer, but it is not USDT-TRC20. Please submit a TRON USDT transaction hash.'));
        }
        if (!$sawReceiverMatch) {
            $details = array();
            if ($lastToAddress !== '') $details[] = 'detected receiver: ' . $lastToAddress;
            if ($lastFromAddress !== '') $details[] = 'sender: ' . $lastFromAddress;
            if ($lastAmountRaw !== '') $details[] = 'amount: ' . UsdtAmount::rawToDecimal($lastAmountRaw) . ' USDT';
            $suffix = $details ? ' (' . implode('; ', $details) . ')' : '';
            return $this->result(array('ok' => false, 'code' => 'receiver_mismatch', 'message' => 'This is a USDT-TRC20 transfer, but it was not sent to this order receiver address.' . $suffix . '.'));
        }

        return $this->result(array('ok' => false, 'code' => 'not_matched', 'message' => 'This transaction could not be matched to this invoice. Please check the network, token, receiver address, and amount.'));
    }

    private function verifyFromTransactionInfo(VerificationRequest $request, string $receiverHex): VerificationResult {
        $headers = array('Accept' => 'application/json', 'Content-Type' => 'application/json');
        if ($this->config->apiKey !== '') {
            $headers['TRON-PRO-API-KEY'] = $this->config->apiKey;
        }

        try {
            $response = $this->http->postJson($this->config->apiBase . '/wallet/gettransactioninfobyid', array('value' => $request->transactionHash), $headers, 20);
        } catch (HttpClientException $e) {
            return $this->result(array('checked' => true, 'ok' => false, 'code' => 'tron_api_error', 'message' => 'Could not connect to the TRON transaction-info API. Please wait a few minutes and try again. Details: ' . $e->getMessage()));
        }

        $info = json_decode($response->body, true);
        if ($response->statusCode < 200 || $response->statusCode >= 300 || !is_array($info)) {
            return $this->result(array('checked' => true, 'ok' => false, 'code' => 'tron_api_invalid_response', 'message' => 'The TRON transaction-info API did not return a valid response. Please wait a few minutes and try again.'));
        }
        if (empty($info) || empty($info['id'])) {
            return $this->result(array('checked' => true, 'ok' => false, 'code' => 'tx_not_found_or_unconfirmed', 'message' => 'This hash was not found as a confirmed TRON transaction yet. Please check the hash or wait a few minutes and try again.'));
        }
        if (!empty($info['receipt']['result']) && strtoupper((string) $info['receipt']['result']) !== 'SUCCESS') {
            return $this->result(array('checked' => true, 'ok' => false, 'code' => 'transaction_failed', 'message' => 'This TRON transaction exists, but its on-chain execution result is not SUCCESS. It cannot be used as payment proof.'));
        }

        $logs = !empty($info['log']) && is_array($info['log']) ? $info['log'] : array();
        if (!$logs) {
            return $this->result(array('checked' => true, 'ok' => false, 'code' => 'tx_found_no_token_logs', 'message' => 'This TRON transaction exists, but no token Transfer logs were found. It is not a confirmed USDT-TRC20 payment transaction.'));
        }

        $sawTransfer = false;
        $sawUsdtTransfer = false;
        $sawReceiverMatch = false;
        $lastToAddress = '';
        $lastFromAddress = '';
        $lastAmountRaw = '';

        foreach ($logs as $log) {
            $topics = !empty($log['topics']) && is_array($log['topics']) ? $log['topics'] : array();
            if (empty($topics[0]) || strtolower(ltrim((string) $topics[0], '0x')) !== self::TRANSFER_TOPIC) {
                continue;
            }
            $sawTransfer = true;

            $contract = AddressCodec::normalizeToHex((string) ($log['address'] ?? ''));
            if ($contract === '' || strtolower($contract) !== $this->config->tokenContractHex) {
                continue;
            }
            $sawUsdtTransfer = true;

            $fromHex20 = !empty($topics[1]) ? substr(strtolower(ltrim((string) $topics[1], '0x')), -40) : '';
            $toHex20 = !empty($topics[2]) ? substr(strtolower(ltrim((string) $topics[2], '0x')), -40) : '';
            $fromHex = $fromHex20 !== '' ? AddressCodec::normalizeToHex($fromHex20) : '';
            $toHex = $toHex20 !== '' ? AddressCodec::normalizeToHex($toHex20) : '';
            $lastFromAddress = $fromHex !== '' ? AddressCodec::formatForDisplay($fromHex) : '';
            $lastToAddress = $toHex !== '' ? AddressCodec::formatForDisplay($toHex) : '';

            $dataHex = strtolower(ltrim((string) ($log['data'] ?? ''), '0x'));
            $valueRaw = DecimalInteger::fromHex($dataHex);
            $lastAmountRaw = $valueRaw;

            if ($toHex === '' || strtolower($toHex) !== strtolower($receiverHex)) {
                continue;
            }
            $sawReceiverMatch = true;

            if ($valueRaw === '') {
                return $this->result(array('checked' => true, 'ok' => false, 'code' => 'amount_parse_failed', 'message' => 'A USDT transfer to the store address was found, but its amount could not be parsed. Please contact support.'));
            }

            [$blockTimestamp, $blockTime] = $this->blockTime(isset($info['blockTimeStamp']) ? (int) $info['blockTimeStamp'] : 0);
            if ($this->isTooOld($request->invoiceCreatedAtUtc, $blockTimestamp)) {
                return $this->result(array('checked' => true, 'ok' => false, 'code' => 'old_transaction', 'message' => 'This is a USDT-TRC20 transfer to the correct store address, but it happened before this invoice was created. Old transactions cannot be reused for new orders. Detected time: ' . $blockTime . ' UTC.'));
            }

            if (DecimalInteger::compare($valueRaw, $request->expectedAmountRaw) < 0) {
                return $this->result(array('checked' => true, 'ok' => false, 'code' => 'amount_too_low', 'message' => 'This is a USDT-TRC20 transfer to the correct store address, but the amount is lower than this invoice. Paid ' . UsdtAmount::rawToDecimal($valueRaw) . ' USDT, expected at least ' . UsdtAmount::rawToDecimal($request->expectedAmountRaw) . ' USDT.'));
            }

            return $this->result(array(
                'checked' => true,
                'ok' => true,
                'from_address' => $lastFromAddress,
                'to_address' => $lastToAddress,
                'amount_raw' => $valueRaw,
                'block_number' => isset($info['blockNumber']) ? (int) $info['blockNumber'] : null,
                'block_timestamp' => $blockTime,
                'raw_response' => $info,
            ));
        }

        if (!$sawTransfer) {
            return $this->result(array('checked' => true, 'ok' => false, 'code' => 'tx_found_no_transfer_event', 'message' => 'This TRON transaction exists, but it does not contain a standard token Transfer event. It cannot be used as a USDT payment proof.'));
        }
        if (!$sawUsdtTransfer) {
            return $this->result(array('checked' => true, 'ok' => false, 'code' => 'wrong_token', 'message' => 'This transaction contains token transfer logs, but none of them are USDT-TRC20. Please submit a TRON USDT transaction hash.'));
        }
        if (!$sawReceiverMatch) {
            $details = array();
            if ($lastToAddress !== '') $details[] = 'detected receiver: ' . $lastToAddress;
            if ($lastFromAddress !== '') $details[] = 'sender: ' . $lastFromAddress;
            if ($lastAmountRaw !== '') $details[] = 'amount: ' . UsdtAmount::rawToDecimal($lastAmountRaw) . ' USDT';
            $suffix = $details ? ' (' . implode('; ', $details) . ')' : '';
            return $this->result(array('checked' => true, 'ok' => false, 'code' => 'receiver_mismatch', 'message' => 'This is a USDT-TRC20 transfer, but it was not sent to this order receiver address.' . $suffix . '.'));
        }

        return $this->result(array('checked' => true, 'ok' => false, 'code' => 'not_matched', 'message' => 'This transaction could not be matched to this invoice. Please check the network, token, receiver address, and amount.'));
    }

    private function blockTime(int $milliseconds): array {
        if ($milliseconds <= 0) {
            return array(0, null);
        }
        $seconds = (int) floor($milliseconds / 1000);
        return array($seconds, gmdate('Y-m-d H:i:s', $seconds));
    }

    private function isTooOld(?string $invoiceCreatedAtUtc, int $blockTimestamp): bool {
        if (!$invoiceCreatedAtUtc || $blockTimestamp <= 0) {
            return false;
        }
        $created = strtotime($invoiceCreatedAtUtc);
        return $created !== false && $blockTimestamp < ($created - 300);
    }

    private function result(array $data): VerificationResult {
        return VerificationResult::fromArray($data);
    }
}
