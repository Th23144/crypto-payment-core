<?php
namespace CryptoPaymentRuntime\Event;

use CryptoPaymentCore\Contracts\AtomicSettlementOutbox;
use CryptoPaymentCore\Domain\Event\DomainEvent;
use DateTimeZone;
use PDO;

final class SqliteOutboxPublisher implements AtomicSettlementOutbox {
    public function __construct(private readonly PDO $pdo) {}
    public function publish(DomainEvent $event): void {
        $s=$this->pdo->prepare('INSERT INTO outbox_events(event_name,payload_json,occurred_at) VALUES(:n,:p,:o)');
        $s->execute([
            ':n'=>$event->name,
            ':p'=>json_encode($event->payload, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
            ':o'=>$event->occurredAt->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),
        ]);
    }
}
