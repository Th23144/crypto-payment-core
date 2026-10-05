<?php
namespace CryptoPaymentCore\Chain;

interface ChainVerifier {
    public function verify(VerificationRequest $request): VerificationResult;
}
