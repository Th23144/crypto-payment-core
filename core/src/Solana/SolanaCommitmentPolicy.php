<?php
namespace CryptoPaymentCore\Solana;

final class SolanaCommitmentPolicy {
    private const RANK = array(
        'processed'=>0,
        'confirmed'=>1,
        'finalized'=>2,
    );

    public function __construct(private readonly string $required) {}

    public function assess(?string $actual): array {
        $actual = strtolower(trim((string) $actual));
        $requiredRank = self::RANK[$this->required] ?? 2;
        $actualRank = self::RANK[$actual] ?? -1;

        if ($actualRank < $requiredRank) {
            return array(
                'ok'=>false,
                'code'=>'insufficient_finality',
                'confirmation_status'=>$actual,
                'required_confirmation_status'=>$this->required,
            );
        }

        return array(
            'ok'=>true,
            'confirmation_status'=>$actual,
            'required_confirmation_status'=>$this->required,
        );
    }
}
