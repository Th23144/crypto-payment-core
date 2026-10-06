<?php
namespace CryptoPaymentRuntime\Webhook;

use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Http\OutboundHttpPolicy;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

final class WebhookDispatcher {
    public function __construct(private readonly PDO $pdo, private readonly RuntimeConfig $config) {}

    public static function signature(string $secret, string $timestamp, string $body): string {
        return 'v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    /** @return array{processed:int,delivered:int,failed:int,disabled:bool} */
    public function run(int $limit=50): array {
        if ($this->config->webhookUrl==='') return ['processed'=>0,'delivered'=>0,'failed'=>0,'disabled'=>true];
        $limit=max(1,min(500,$limit));
        $now=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->format(DATE_ATOM);
        $stmt=$this->pdo->prepare('SELECT * FROM outbox_events WHERE delivered_at IS NULL AND (next_attempt_at IS NULL OR next_attempt_at <= :now) ORDER BY id ASC LIMIT '.$limit);
        $stmt->execute([':now'=>$now]);
        $rows=$stmt->fetchAll();
        $stats=['processed'=>0,'delivered'=>0,'failed'=>0,'disabled'=>false];
        foreach($rows as $row) {
            $stats['processed']++;
            $payload=json_decode((string)$row['payload_json'],true) ?: [];
            $envelope=['id'=>(string)$row['id'],'event'=>(string)$row['event_name'],'data'=>$payload,'occurred_at'=>(string)$row['occurred_at']];
            $body=json_encode($envelope,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            $timestamp=(string)time();
            $sig=self::signature($this->config->webhookSecret,$timestamp,$body);
            [$ok,$error]=$this->post($body,$timestamp,$sig);
            if ($ok) {
                $u=$this->pdo->prepare('UPDATE outbox_events SET delivered_at=:d, attempts=attempts+1, last_error=NULL, next_attempt_at=NULL WHERE id=:id');
                $u->execute([':d'=>(new DateTimeImmutable('now',new DateTimeZone('UTC')))->format(DATE_ATOM),':id'=>$row['id']]);
                $stats['delivered']++;
            } else {
                $attempts=((int)$row['attempts'])+1;
                $delay=min(3600,30*(2 ** min(7,max(0,$attempts-1))));
                $next=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->modify('+'.$delay.' seconds')->format(DATE_ATOM);
                $u=$this->pdo->prepare('UPDATE outbox_events SET attempts=:a, last_error=:e, next_attempt_at=:n WHERE id=:id');
                $u->execute([':a'=>$attempts,':e'=>substr($error,0,1000),':n'=>$next,':id'=>$row['id']]);
                $stats['failed']++;
            }
        }
        return $stats;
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
