<?php
namespace CryptoPaymentCore\Solana;

use CryptoPaymentCore\Chain\VerificationResult;

final class SolanaProviderFailover {
    private const FAILOVER_CODES = array(
        'chain_provider_error',
        'chain_provider_invalid_response',
        'provider_network_mismatch',
        'not_found_or_unconfirmed',
        'insufficient_finality',
        'chain_view_inconsistent',
    );

    /** @param list<SolanaJsonRpcClient> $providers */
    public static function verify(array $providers, callable $attempt): VerificationResult {
        $last = null;
        $count = count($providers);
        foreach ($providers as $index => $provider) {
            $result = $attempt($provider, $index);
            if (!$result instanceof VerificationResult) {
                throw new \RuntimeException('Solana provider attempt must return VerificationResult.');
            }

            $data = $result->toArray();
            $data['provider_index'] = $index;
            $data['provider_attempts'] = $index + 1;
            $data['provider_count'] = $count;
            $result = VerificationResult::fromArray($data);

            if ($result->isOk()) {
                return $result;
            }

            $last = $result;
            $code = strtolower((string) ($result->code() ?? ''));
            if (!in_array($code, self::FAILOVER_CODES, true) || $index === $count - 1) {
                return $result;
            }
        }

        return $last ?? VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_error'));
    }
}
