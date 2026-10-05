<?php
namespace CryptoPaymentCore\Evm;

use CryptoPaymentCore\Chain\VerificationResult;

final class EvmProviderFailover {
    private const FAILOVER_CODES = array(
        'chain_provider_error',
        'chain_provider_invalid_response',
        'provider_chain_mismatch',
        'not_found_or_unconfirmed',
        'insufficient_confirmations',
        'chain_view_inconsistent',
        'chain_reorg_or_inconsistent_view',
    );

    /**
     * Run a complete verification attempt against one provider at a time.
     * Deterministic payment failures never fall through to another provider.
     *
     * @param list<EvmJsonRpcClient> $providers
     */
    public static function verify(array $providers, callable $attempt): VerificationResult {
        $last = null;
        $count = count($providers);

        foreach ($providers as $index => $provider) {
            $result = $attempt($provider, $index);
            if (!$result instanceof VerificationResult) {
                throw new \RuntimeException('EVM provider attempt must return VerificationResult.');
            }

            if ($result->isOk()) {
                return self::withProviderMeta($result, $index, $count);
            }

            $last = self::withProviderMeta($result, $index, $count);
            $code = strtolower((string) ($result->code() ?? ''));
            if (!in_array($code, self::FAILOVER_CODES, true) || $index === $count - 1) {
                return $last;
            }
        }

        return $last ?? VerificationResult::fromArray(array(
            'ok'=>false,
            'code'=>'chain_provider_error',
            'provider_attempts'=>0,
        ));
    }

    private static function withProviderMeta(VerificationResult $result, int $index, int $count): VerificationResult {
        $data = $result->toArray();
        $data['provider_index'] = $index;
        $data['provider_attempts'] = $index + 1;
        $data['provider_count'] = $count;
        return VerificationResult::fromArray($data);
    }
}
