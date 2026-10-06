<?php
namespace CryptoPaymentRuntime\Lifecycle;

use CryptoPaymentCore\Application\PaymentApplicationService;
use CryptoPaymentCore\Contracts\Clock;
use PDO;

final class ExpirySweeper {
    public function __construct(
        private readonly PDO $pdo,
        private readonly PaymentApplicationService $service,
        private readonly Clock $clock
    ) {}

    public function run(int $limit = 500): array {
        $limit = max(1, min(5000, $limit));
        $stmt = $this->pdo->prepare(
            "SELECT payment_id, expires_at, grace_period_seconds
             FROM payments
             WHERE expires_at IS NOT NULL
               AND status IN ('waiting_payment','partially_paid','verification_failed')
             ORDER BY expires_at ASC
             LIMIT :limit"
        );
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        $now = $this->clock->now();
        $checked = 0;
        $expired = 0;
        foreach ($stmt->fetchAll() ?: array() as $row) {
            $expiresAt = new \DateTimeImmutable((string) $row['expires_at']);
            $grace = max(0, (int) ($row['grace_period_seconds'] ?? 0));
            $effective = $grace > 0 ? $expiresAt->modify('+' . $grace . ' seconds') : $expiresAt;
            if ($effective >= $now) {
                continue;
            }

            $checked++;
            $payment = $this->service->refresh((string) $row['payment_id']);
            if ($payment->status() === 'expired') {
                $expired++;
            }
        }

        return array('checked'=>$checked,'expired'=>$expired,'at'=>$now->format(DATE_ATOM));
    }
}
