<?php
namespace CryptoPaymentCore\Chain;

final class BlockConfirmationPolicy {
    public function __construct(private readonly int $minimumConfirmations) {
        if ($minimumConfirmations < 1) {
            throw new \InvalidArgumentException('Minimum confirmations must be at least one.');
        }
    }

    public function assess(int $transactionBlock, int $latestBlock): array {
        if ($transactionBlock <= 0 || $latestBlock <= 0) {
            return array(
                'ok'=>false,
                'code'=>'chain_provider_invalid_response',
                'confirmations'=>0,
                'required_confirmations'=>$this->minimumConfirmations,
            );
        }
        if ($latestBlock < $transactionBlock) {
            return array(
                'ok'=>false,
                'code'=>'chain_view_inconsistent',
                'confirmations'=>0,
                'required_confirmations'=>$this->minimumConfirmations,
            );
        }

        $confirmations = $latestBlock - $transactionBlock + 1;
        if ($confirmations < $this->minimumConfirmations) {
            return array(
                'ok'=>false,
                'code'=>'insufficient_confirmations',
                'confirmations'=>$confirmations,
                'required_confirmations'=>$this->minimumConfirmations,
            );
        }

        return array(
            'ok'=>true,
            'confirmations'=>$confirmations,
            'required_confirmations'=>$this->minimumConfirmations,
        );
    }
}
