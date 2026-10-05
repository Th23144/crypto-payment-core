<?php
namespace CryptoPaymentCore\Chain;

final class VerificationResult {
    public function __construct(private readonly array $data) {}

    public static function fromArray(array $data): self {
        return new self($data);
    }

    public function isOk(): bool {
        return !empty($this->data['ok']);
    }

    public function code(): ?string {
        return isset($this->data['code']) ? (string) $this->data['code'] : null;
    }

    public function toArray(): array {
        return $this->data;
    }
}
