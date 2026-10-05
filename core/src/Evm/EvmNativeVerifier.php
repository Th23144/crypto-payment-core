<?php
namespace CryptoPaymentCore\Evm;

use CryptoPaymentCore\Chain\ChainVerifier;
use CryptoPaymentCore\Chain\VerificationRequest;
use CryptoPaymentCore\Chain\VerificationResult;
use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Http\HttpClientException;
use CryptoPaymentCore\Support\DecimalInteger;

final class EvmNativeVerifier implements ChainVerifier {
    private readonly EvmJsonRpcClient $rpc;

    public function __construct(HttpClient $http, private readonly EvmNetworkConfig $config) {
        $this->rpc = new EvmJsonRpcClient($http, $config->rpcUrl);
    }

    public function verify(VerificationRequest $request): VerificationResult {
        $txHash = TransactionReference::normalize($request->transactionHash);
        $receiver = AddressCodec::normalize($request->receiverAddress);
        if ($txHash === '') {
            return VerificationResult::fromArray(array('ok'=>false,'code'=>'invalid_format'));
        }
        if ($receiver === '') {
            return VerificationResult::fromArray(array('ok'=>false,'code'=>'config_receiver_invalid'));
        }

        try {
            $providerChainId = EvmQuantity::toInt((string) $this->rpc->call('eth_chainId', array()));
            if ($providerChainId !== $this->config->chainId) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'provider_chain_mismatch'));
            }

            $transaction = $this->rpc->call('eth_getTransactionByHash', array($txHash));
            if ($transaction === null) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'not_found_or_unconfirmed'));
            }
            if (!is_array($transaction)) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_invalid_response'));
            }

            $providerHash = TransactionReference::normalize((string) ($transaction['hash'] ?? ''));
            if ($providerHash === '' || !hash_equals($txHash, $providerHash)) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_invalid_response'));
            }

            $to = AddressCodec::normalize((string) ($transaction['to'] ?? ''));
            if ($to === '' || $to !== $receiver) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'receiver_mismatch'));
            }

            $amountRaw = EvmQuantity::toDecimal((string) ($transaction['value'] ?? ''));
            if ($amountRaw === '') {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'amount_parse_failed'));
            }
            if (DecimalInteger::compare($amountRaw, $request->expectedAmountRaw) < 0) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'amount_too_low','amount_raw'=>$amountRaw));
            }

            $receipt = $this->rpc->call('eth_getTransactionReceipt', array($txHash));
            if ($receipt === null) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'not_found_or_unconfirmed'));
            }
            if (!is_array($receipt) || strtolower((string) ($receipt['status'] ?? '')) !== '0x1') {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'transaction_failed'));
            }

            $receiptHash = TransactionReference::normalize((string) ($receipt['transactionHash'] ?? $txHash));
            if ($receiptHash === '' || !hash_equals($txHash, $receiptHash)) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_invalid_response'));
            }

            $blockNumberHex = (string) ($receipt['blockNumber'] ?? '');
            $blockNumber = EvmQuantity::toInt($blockNumberHex);
            if ($blockNumber <= 0) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_invalid_response'));
            }
            if (!empty($transaction['blockNumber'])
                && EvmQuantity::toInt((string) $transaction['blockNumber']) !== $blockNumber) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_invalid_response'));
            }

            $latest = EvmQuantity::toInt((string) $this->rpc->call('eth_blockNumber', array()));
            $confirmations = max(0, $latest - $blockNumber + 1);
            if ($confirmations < $this->config->minimumConfirmations) {
                return VerificationResult::fromArray(array(
                    'ok'=>false,
                    'code'=>'insufficient_confirmations',
                    'confirmations'=>$confirmations,
                    'required_confirmations'=>$this->config->minimumConfirmations,
                ));
            }

            $block = $this->rpc->call('eth_getBlockByNumber', array($blockNumberHex, false));
            if (!is_array($block)) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_invalid_response'));
            }
            $blockTimestamp = EvmQuantity::toInt((string) ($block['timestamp'] ?? ''));
            if ($blockTimestamp <= 0) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_invalid_response'));
            }

            if ($request->invoiceCreatedAtUtc) {
                $created = strtotime($request->invoiceCreatedAtUtc . ' UTC');
                if ($created && $blockTimestamp < ($created - 300)) {
                    return VerificationResult::fromArray(array('ok'=>false,'code'=>'old_transaction'));
                }
            }

            return VerificationResult::fromArray(array(
                'ok'=>true,
                'amount_raw'=>$amountRaw,
                'from_address'=>AddressCodec::normalize((string) ($transaction['from'] ?? '')),
                'to_address'=>$receiver,
                'block_number'=>$blockNumber,
                'block_timestamp'=>gmdate('Y-m-d H:i:s', $blockTimestamp),
                'confirmations'=>$confirmations,
                'raw_response'=>array(
                    'transaction'=>$transaction,
                    'receipt'=>$receipt,
                    'block'=>array('number'=>$blockNumberHex,'timestamp'=>(string) ($block['timestamp'] ?? '')),
                    'provider_chain_id'=>$providerChainId,
                ),
            ));
        } catch (HttpClientException $e) {
            return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_error'));
        } catch (\Throwable $e) {
            return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_invalid_response'));
        }
    }
}
