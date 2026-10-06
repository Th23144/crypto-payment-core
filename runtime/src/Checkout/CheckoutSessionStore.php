<?php
namespace CryptoPaymentRuntime\Checkout;

interface CheckoutSessionStore {
    public function save(CheckoutSession $session,string $idempotencyKey,string $requestHash):void;
    public function findById(string $sessionId):?CheckoutSession;
    public function findByPublicToken(string $publicToken):?CheckoutSession;

    /** @return array{request_hash:string,session:CheckoutSession}|null */
    public function findByIdempotencyKey(string $idempotencyKey):?array;
}
