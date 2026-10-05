<?php
namespace CryptoPaymentCore\Evm;

use CryptoPaymentCore\Chain\ChainVerifier;
use CryptoPaymentCore\Chain\VerificationRequest;
use CryptoPaymentCore\Chain\VerificationResult;
use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Http\HttpClientException;
use CryptoPaymentCore\Support\DecimalInteger;

final class EvmErc20Verifier implements ChainVerifier {
    private const TRANSFER_TOPIC = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';

    public function __construct(
        private readonly HttpClient $http,
        private readonly EvmNetworkConfig $config
    ) {}

    public function verify(VerificationRequest $request): VerificationResult {
        $tx = TransactionReference::normalize($request->transactionHash);
        $receiver = AddressCodec::normalize($request->receiverAddress);
        if ($tx === '') {
            return VerificationResult::fromArray(array('ok'=>false,'code'=>'invalid_format'));
        }
        if ($receiver === '') {
            return VerificationResult::fromArray(array('ok'=>false,'code'=>'config_receiver_invalid'));
        }

        try {
            $providerChainId = $this->hexToInt((string) $this->rpc('eth_chainId', array()));
            if ($providerChainId !== $this->config->chainId) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'provider_chain_mismatch'));
            }

            $receipt = $this->rpc('eth_getTransactionReceipt', array($tx));
            if ($receipt === null) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'not_found_or_unconfirmed'));
            }
            if (!is_array($receipt)) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_invalid_response'));
            }
            if (strtolower((string) ($receipt['status'] ?? '')) !== '0x1') {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'transaction_failed'));
            }

            $blockNumberHex = (string) ($receipt['blockNumber'] ?? '');
            $blockNumber = $this->hexToInt($blockNumberHex);
            if ($blockNumber <= 0) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_invalid_response'));
            }

            $latest = $this->hexToInt((string) $this->rpc('eth_blockNumber', array()));
            $confirmations = max(0, $latest - $blockNumber + 1);
            if ($confirmations < $this->config->minimumConfirmations) {
                return VerificationResult::fromArray(array(
                    'ok'=>false,
                    'code'=>'insufficient_confirmations',
                    'confirmations'=>$confirmations,
                    'required_confirmations'=>$this->config->minimumConfirmations,
                ));
            }

            $block = $this->rpc('eth_getBlockByNumber', array($blockNumberHex, false));
            if (!is_array($block) || empty($block['timestamp'])) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_invalid_response'));
            }
            $blockTimestamp = $this->hexToInt((string) $block['timestamp']);
            if ($blockTimestamp <= 0) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_invalid_response'));
            }
            if ($request->invoiceCreatedAtUtc) {
                $created = strtotime($request->invoiceCreatedAtUtc . ' UTC');
                if ($created && $blockTimestamp < ($created - 300)) {
                    return VerificationResult::fromArray(array('ok'=>false,'code'=>'old_transaction'));
                }
            }

            $logs = isset($receipt['logs']) && is_array($receipt['logs']) ? $receipt['logs'] : array();
            $sawTransfer = false;
            $sawConfiguredToken = false;
            $sawReceiver = false;
            $total = '0';
            $firstFrom = '';

            foreach ($logs as $log) {
                if (!is_array($log)) continue;
                $topics = isset($log['topics']) && is_array($log['topics']) ? $log['topics'] : array();
                if (count($topics) < 3 || strtolower((string) $topics[0]) !== self::TRANSFER_TOPIC) {
                    continue;
                }
                $sawTransfer = true;

                $contract = AddressCodec::normalize((string) ($log['address'] ?? ''));
                if ($contract === '' || $contract !== $this->config->tokenContract) {
                    continue;
                }
                $sawConfiguredToken = true;

                $to = $this->topicAddress((string) $topics[2]);
                if ($to === '' || $to !== $receiver) {
                    continue;
                }
                $sawReceiver = true;

                $from = $this->topicAddress((string) $topics[1]);
                if ($firstFrom === '' && $from !== '') {
                    $firstFrom = $from;
                }

                $amount = DecimalInteger::fromHex((string) ($log['data'] ?? ''));
                if ($amount === '') {
                    return VerificationResult::fromArray(array('ok'=>false,'code'=>'amount_parse_failed'));
                }
                $total = DecimalInteger::add($total, $amount);
            }

            if (!$sawTransfer) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'no_transfer_event'));
            }
            if (!$sawConfiguredToken) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'wrong_token'));
            }
            if (!$sawReceiver) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'receiver_mismatch'));
            }
            if (DecimalInteger::compare($total, $request->expectedAmountRaw) < 0) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'amount_too_low','amount_raw'=>$total));
            }

            return VerificationResult::fromArray(array(
                'ok'=>true,
                'amount_raw'=>$total,
                'from_address'=>$firstFrom,
                'to_address'=>$receiver,
                'block_number'=>$blockNumber,
                'block_timestamp'=>gmdate('Y-m-d H:i:s', $blockTimestamp),
                'confirmations'=>$confirmations,
                'raw_response'=>array(
                    'transaction_hash'=>$tx,
                    'receipt'=>$receipt,
                    'block'=>array('number'=>$blockNumberHex,'timestamp'=>(string)$block['timestamp']),
                    'provider_chain_id'=>$providerChainId,
                ),
            ));
        } catch (HttpClientException $e) {
            return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_error'));
        } catch (Throwable $e) {
            return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_invalid_response'));
        }
    }

    private function rpc(string $method, array $params): mixed {
        $response = $this->http->postJson($this->config->rpcUrl, array(
            'jsonrpc'=>'2.0',
            'id'=>1,
            'method'=>$method,
            'params'=>$params,
        ), array('Accept'=>'application/json'), 20);

        if ($response->statusCode < 200 || $response->statusCode >= 300) {
            throw new HttpClientException('EVM RPC HTTP error.');
        }
        $decoded = json_decode($response->body, true);
        if (!is_array($decoded) || array_key_exists('error', $decoded) || !array_key_exists('result', $decoded)) {
            throw new RuntimeException('Invalid EVM RPC response.');
        }
        return $decoded['result'];
    }

    private function topicAddress(string $topic): string {
        $topic = strtolower(trim($topic));
        if (str_starts_with($topic, '0x')) {
            $topic = substr($topic, 2);
        }
        if (!preg_match('/^[a-f0-9]{64}$/', $topic)) {
            return '';
        }
        return AddressCodec::normalize(substr($topic, -40));
    }

    private function hexToInt(string $hex): int {
        $hex = strtolower(trim($hex));
        if (str_starts_with($hex, '0x')) {
            $hex = substr($hex, 2);
        }
        if ($hex === '' || !preg_match('/^[a-f0-9]+$/', $hex)) {
            return 0;
        }
        return (int) hexdec($hex);
    }
}
