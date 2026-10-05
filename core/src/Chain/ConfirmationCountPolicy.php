<?php
namespace CryptoPaymentCore\Chain;

final class ConfirmationCountPolicy {
    public function __construct(private readonly int $minimumConfirmations) {
        if ($minimumConfirmations < 1) {
            throw new \InvalidArgumentException('Minimum confirmations must be at least one.');
        }
    }

    public function assess(int $confirmations): array {
        if ($confirmations < 0) {
            return array(
                'ok'=>false,
                'code'=>'chain_reorg_or_inconsistent_view',
                'confirmations'=>$confirmations,
                'required_confirmations'=>$this->minimumConfirmations,
            );
        }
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
