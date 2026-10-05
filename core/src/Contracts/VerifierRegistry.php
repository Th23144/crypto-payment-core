<?php
namespace CryptoPaymentCore\Contracts;

use CryptoPaymentCore\Chain\ChainVerifier;

interface VerifierRegistry {
    public function forAsset(string $chainCode, string $tokenCode): ChainVerifier;
}
