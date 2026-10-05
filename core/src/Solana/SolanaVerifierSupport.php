<?php
namespace CryptoPaymentCore\Solana;

use CryptoPaymentCore\Chain\VerificationResult;
use CryptoPaymentCore\Http\HttpClientException;

final class SolanaVerifierSupport {
    /**
     * @return VerificationResult|array{status:array,transaction:array,slot:int,block_time:int,finality:array}
     */
    public static function load(
        SolanaJsonRpcClient $rpc,
        SolanaNetworkConfig $config,
        string $signature,
        ?string $invoiceCreatedAtUtc
    ): VerificationResult|array {
        try {
            $genesis = AddressCodec::normalize((string) $rpc->call('getGenesisHash', array()));
            if ($genesis === '' || !hash_equals($config->genesisHash, $genesis)) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'provider_network_mismatch'));
            }

            $statusResult = $rpc->call('getSignatureStatuses', array(
                array($signature),
                array('searchTransactionHistory'=>true),
            ));
            if (!is_array($statusResult)) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_invalid_response'));
            }
            $status = $statusResult['value'][0] ?? null;
            if (!is_array($status)) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'not_found_or_unconfirmed'));
            }
            if (array_key_exists('err', $status) && $status['err'] !== null) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'transaction_failed'));
            }

            $finality = (new SolanaCommitmentPolicy($config->commitment))
                ->assess(isset($status['confirmationStatus']) ? (string) $status['confirmationStatus'] : null);
            if (empty($finality['ok'])) {
                return VerificationResult::fromArray($finality);
            }

            $tx = $rpc->call('getTransaction', array(
                $signature,
                array(
                    'encoding'=>'jsonParsed',
                    'commitment'=>$config->commitment,
                    'maxSupportedTransactionVersion'=>0,
                ),
            ));
            if ($tx === null) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'not_found_or_unconfirmed'));
            }
            if (!is_array($tx)
                || !isset($tx['transaction'])
                || !is_array($tx['transaction'])
                || !isset($tx['meta'])
                || !is_array($tx['meta'])) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_invalid_response'));
            }
            if (($tx['meta']['err'] ?? null) !== null) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'transaction_failed'));
            }

            $signatures = $tx['transaction']['signatures'] ?? array();
            if (!is_array($signatures) || !isset($signatures[0]) || !hash_equals($signature, (string) $signatures[0])) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_invalid_response'));
            }

            $slot = (int) ($tx['slot'] ?? 0);
            $statusSlot = (int) ($status['slot'] ?? 0);
            if ($slot <= 0 || ($statusSlot > 0 && $slot !== $statusSlot)) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_view_inconsistent'));
            }

            $blockTime = (int) ($tx['blockTime'] ?? 0);
            if ($blockTime <= 0) {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_invalid_response'));
            }

            if ($invoiceCreatedAtUtc) {
                $created = strtotime($invoiceCreatedAtUtc . ' UTC');
                if ($created && $blockTime < ($created - 300)) {
                    return VerificationResult::fromArray(array('ok'=>false,'code'=>'old_transaction'));
                }
            }

            return array(
                'status'=>$status,
                'transaction'=>$tx,
                'slot'=>$slot,
                'block_time'=>$blockTime,
                'finality'=>$finality,
            );
        } catch (HttpClientException $e) {
            return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_error'));
        } catch (\Throwable $e) {
            return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_invalid_response'));
        }
    }
}
