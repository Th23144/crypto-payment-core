<?php
namespace CryptoPaymentCore\Contracts;

use CryptoPaymentCore\Domain\Event\DomainEvent;

interface EventPublisher {
    public function publish(DomainEvent $event): void;
}
