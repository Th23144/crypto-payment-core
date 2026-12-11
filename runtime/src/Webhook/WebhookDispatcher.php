<?php
namespace CryptoPaymentRuntime\Webhook;

use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Http\OutboundHttpPolicy;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * At-least-once HTTP delivery with an atomic SQLite lease per outbox event.
 * Merchant consumers must still deduplicate by stable (source, event id):
 * a process can crash after HTTP success but before acknowledging delivery.
 */
final class WebhookDispatcher {
    public function __construct(private readonly PDO $pdo, private readonly RuntimeConfig $config) {}

    public static function signature(string $secret, string $timestamp, string $body): string {
        return 'v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    /** @return array{processed:int,delivered:int,failed:int,disabled:bool} */
    public function run(int $limit=50): array {
        if ($this->config->webhookUrl==='') return ['processed'=>0,'delivered'=>0,'failed'=>0,'disabled'=>true];
        $limit=max(1,min(500,$limit));
        $now=self::now();
        $stmt=$this->pdo->prepare(
            'SELECT * FROM outbox_events WHERE delivered_at IS NULL '
            .'AND (next_attempt_at IS NULL OR next_attempt_at <= :now) '
            .'AND (lease_token IS NULL OR lease_expires_at IS NULL OR lease_expires_at <= :now) '
            .'ORDER BY id ASC LIMIT '.$limit
        );
        $stmt->execute([':now'=>$now]);
        $rows=$stmt->fetchAll();
        $stats=['processed'=>0,'delivered'=>0,'failed'=>0,'disabled'=>false];

        // The HTTP timeout cannot normally exceed 120 seconds. A 180-second
        // lease provides a margin for the response and local SQLite writes.
        // This is not a guarantee against process suspension past the lease.
        $leaseSeconds=max(180,$this->config->webhookTimeoutSeconds+60);
        $claim=$this->pdo->prepare(
            'UPDATE outbox_events SET lease_token=:token, lease_expires_at=:expires '
            .'WHERE id=:id AND delivered_at IS NULL AND attempts=:attempts '
            .'AND (next_attempt_at IS NULL OR next_attempt_at <= :now) '
            .'AND (lease_token IS NULL OR lease_expires_at IS NULL OR lease_expires_at <= :now)'
        );
        $delivered=$this->pdo->prepare(
            'UPDATE outbox_events SET delivered_at=:d, attempts=attempts+1, '
            .'last_error=NULL, next_attempt_at=NULL, lease_token=NULL, lease_expires_at=NULL '
            .'WHERE id=:id AND lease_token=:token AND delivered_at IS NULL'
        );
        $failed=$this->pdo->prepare(
            'UPDATE outbox_events SET attempts=attempts+1, last_error=:e, next_attempt_at=:n, '
            .'lease_token=NULL, lease_expires_at=NULL '
            .'WHERE id=:id AND lease_token=:token AND delivered_at IS NULL'
        );
        $release=$this->pdo->prepare(
            'UPDATE outbox_events SET lease_token=NULL, lease_expires_at=NULL '
            .'WHERE id=:id AND lease_token=:token AND delivered_at IS NULL'
        );

        foreach ($rows as $row) {
            $id=$row['id'];
            $token=bin2hex(random_bytes(24));
            $claimNow=self::now();
            $expires=(new DateTimeImmutable($claimNow))->modify('+'.$leaseSeconds.' seconds')->format(DATE_ATOM);
            // A long batch can retain a stale retry snapshot. Skip if another
            // worker has recorded an attempt since this row was selected.
            $claim->execute([':token'=>$token,':expires'=>$expires,':id'=>$id,':now'=>$claimNow,':attempts'=>(int)$row['attempts']]);
            if ($claim->rowCount()!==1) continue; // Owned, delivered, or changed since selection.
            $stats['processed']++;

            try {
                $payload=json_decode((string)$row['payload_json'],true) ?: [];
                $envelope=['id'=>(string)$id,'event'=>(string)$row['event_name'],
                    'data'=>$payload,'occurred_at'=>(string)$row['occurred_at']];
                $body=json_encode($envelope,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
                $timestamp=(string)time();
                $sig=self::signature($this->config->webhookSecret,$timestamp,$body);
                [$ok,$error]=$this->post($body,$timestamp,$sig);
                if ($ok) {
                    $delivered->execute([':d'=>self::now(),':id'=>$id,':token'=>$token]);
                    if ($delivered->rowCount()===1) $stats['delivered']++;
                } else {
                    $attempts=((int)$row['attempts'])+1;
                    $delay=min(3600,30*(2 ** min(7,max(0,$attempts-1))));
                    $next=(new DateTimeImmutable(self::now()))->modify('+'.$delay.' seconds')->format(DATE_ATOM);
                    $failed->execute([':e'=>substr($error,0,1000),':n'=>$next,':id'=>$id,':token'=>$token]);
                    if ($failed->rowCount()===1) $stats['failed']++;
                }
            } catch (\Throwable $error) {
                // Do not leave an unexpired lease after a local exception.
                // Fencing ensures an old worker cannot release a successor's lease.
                $release->execute([':id'=>$id,':token'=>$token]);
                throw $error;
            }
        }
        return $stats;
    }

    private static function now(): string {
        return (new DateTimeImmutable('now',new DateTimeZone('UTC')))->format(DATE_ATOM);
    }

    private function post(string $body,string $timestamp,string $signature): array {
        OutboundHttpPolicy::assertUrl($this->config->webhookUrl,'Webhook URL');
        $options=OutboundHttpPolicy::streamHttpOptions(
            'POST',$body,[
                'Content-Type'=>'application/json',
                'User-Agent'=>'CryptoPaymentCore/0.4',
                'X-CryptoPay-Timestamp'=>$timestamp,
                'X-CryptoPay-Signature'=>$signature,
            ],$this->config->webhookTimeoutSeconds
        );
        $ctx=stream_context_create(['http'=>$options]);
        $result=@file_get_contents($this->config->webhookUrl,false,$ctx);
        $status=0; foreach(($http_response_header ?? []) as $line) if (preg_match('#^HTTP/\S+\s+(\d{3})#',$line,$m)) {$status=(int)$m[1];break;}
        if ($status>=200 && $status<300) return [true,''];
        return [false,$status>0?'HTTP '.$status:'network_error'];
    }
}
