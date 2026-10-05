<?php
namespace CryptoPaymentCore\Domain\Event;

use DateTimeImmutable;

final class DomainEvent {
    public function __construct(
        public readonly string $name,
        public readonly array $payload,
        public readonly DateTimeImmutable $occurredAt
    ) {}
}
