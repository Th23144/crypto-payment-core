<?php
namespace CryptoPaymentRuntime\ReceivingAddress;

use DateTimeImmutable;

interface ReceivingAddressDerivationStore {
    /** @return array{chain:string,asset:string,network:string,descriptor_fingerprint:string,next_index:int,created_at:string,updated_at:string}|null */
    public function state(string $chainCode,string $assetCode,string $networkCode):?array;

    /** @return array{chain:string,asset:string,network:string,descriptor_fingerprint:string,next_index:int,created_at:string,updated_at:string} */
    public function initialize(
        string $chainCode,
        string $assetCode,
        string $networkCode,
        string $descriptorFingerprint,
        DateTimeImmutable $now
    ):array;

    public function advance(
        string $chainCode,
        string $assetCode,
        string $networkCode,
        string $descriptorFingerprint,
        int $expectedIndex,
        int $nextIndex,
        DateTimeImmutable $now
    ):bool;
}
