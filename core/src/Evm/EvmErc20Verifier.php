<?php
namespace CryptoPaymentCore\Evm;

use CryptoPaymentCore\Chain\BlockConfirmationPolicy;
use CryptoPaymentCore\Chain\ChainVerifier;
use CryptoPaymentCore\Chain\VerificationRequest;
use CryptoPaymentCore\Chain\VerificationResult;
use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Http\HttpClientException;
use CryptoPaymentCore\Support\DecimalInteger;

final class EvmErc20Verifier implements ChainVerifier {
    private const TRANSFER_TOPIC = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';

    /** @var list<EvmJsonRpcClient> */
    private readonly array $providers;
    private readonly BlockConfirmationPolicy $finality;

    public function __construct(HttpClient $http, private readonly EvmNetworkConfig $config) {
        if ($config->tokenContract === null) {
            throw new \InvalidArgumentException('ERC-20 verifier requires a token contract.');
        }
        $this->providers = array_map(
            static fn(string $url): EvmJsonRpcClient => new EvmJsonRpcClient($http, $url),
            $config->rpcUrls
        );
        $this->finality = new BlockConfirmationPolicy($config->minimumConfirmations);
    }

    public function verify(VerificationRequest $request): VerificationResult {
        $tx = TransactionReference::normalize($request->transactionHash);
        $receiver = AddressCodec::normalize($request->receiverAddress);
        if ($tx === '') {
            return VerificationResult::fromArray(array('ok'=>false,'code'=>'invalid_format'));
        }
        if ($receiver === '') {
            return VerificationResult::fromArray(array('ok'=>false,'code'=>'config_receiver_invalid'));
        }

        return EvmProviderFailover::verify(
            $this->providers,
            fn(EvmJsonRpcClient $rpc): VerificationResult => $this->verifyAgainst($rpc, $request, $tx, $receiver)
        );
    }

    private function verifyAgainst(EvmJsonRpcClient $rpc, VerificationRequest $request, string $tx, string $receiver): VerificationResult {
        try {
            $providerChainId = EvmQuantity::toInt((string) $rpc->call('eth_chainId', array()));
            if ($providerChainId !== $this->config->chainId) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'provider_chain_mismatch'));
            }

            $receipt = $rpc->call('eth_getTransactionReceipt', array($tx));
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
            $blockNumber = EvmQuantity::toInt($blockNumberHex);
            if ($blockNumber <= 0) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_invalid_response'));
            }

            $latest = EvmQuantity::toInt((string) $rpc->call('eth_blockNumber', array()));
            $assessment = $this->finality->assess($blockNumber, $latest);
            if (empty($assessment['ok'])) {
                return VerificationResult::fromArray($assessment);
            }

            $block = $rpc->call('eth_getBlockByNumber', array($blockNumberHex, false));
            if (!is_array($block) || empty($block['timestamp'])) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_invalid_response'));
            }

            $receiptBlockHash = TransactionReference::normalize((string) ($receipt['blockHash'] ?? ''));
            $blockHash = TransactionReference::normalize((string) ($block['hash'] ?? ''));
            if ($receiptBlockHash === '' || $blockHash === '' || !hash_equals($receiptBlockHash, $blockHash)) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_reorg_or_inconsistent_view'));
            }

            $blockTimestamp = EvmQuantity::toInt((string) $block['timestamp']);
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
                'block_hash'=>$blockHash,
                'block_timestamp'=>gmdate('Y-m-d H:i:s', $blockTimestamp),
                'confirmations'=>$assessment['confirmations'],
                'raw_response'=>array(
                    'transaction_hash'=>$tx,
                    'receipt'=>$receipt,
                    'block'=>array('number'=>$blockNumberHex,'hash'=>$blockHash,'timestamp'=>(string)$block['timestamp']),
                    'provider_chain_id'=>$providerChainId,
                ),
            ));
        } catch (HttpClientException $e) {
            return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_error'));
        } catch (\Throwable $e) {
            return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_invalid_response'));
        }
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
}
