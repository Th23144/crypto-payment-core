<?php
require_once dirname(__DIR__) . '/autoload.php';

use CryptoPaymentCore\Chain\VerificationRequest;
use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Http\StreamHttpClient;
use CryptoPaymentRuntime\Webhook\WebhookDispatcher;
use CryptoPaymentCore\Tron\TronGridUsdtVerifier;
use CryptoPaymentCore\Tron\TronNetworkConfig;

final class MemoryWebhookStatement extends PDOStatement {
    private array $params=[];
    private int $affected=0;
    public function __construct(private readonly MemoryWebhookPdo $memory, private readonly string $sql) {}
    public function execute(?array $params=null):bool {
        $this->params=$params ?? [];
        $this->affected=0;
        $id=(int)($this->params[':id']??0);
        if (str_starts_with($this->sql,'UPDATE outbox_events SET lease_token=:token')) {
            foreach ($this->memory->rows as &$row) {
                if ((int)$row['id']!==$id || $row['delivered_at']!==null
                    || (int)$row['attempts']!==(int)$this->params[':attempts']) continue;
                $now=(string)$this->params[':now'];
                if ($row['next_attempt_at']!==null && $row['next_attempt_at']>$now) continue;
                if ($row['lease_token']!==null && $row['lease_expires_at']!==null
                    && $row['lease_expires_at']>$now) continue;
                $row['lease_token']=(string)$this->params[':token'];
                $row['lease_expires_at']=(string)$this->params[':expires'];
                $this->affected++;
            }
            unset($row);
        } elseif (str_starts_with($this->sql,'UPDATE outbox_events SET delivered_at=')) {
            foreach ($this->memory->rows as &$row) {
                if ((int)$row['id']!==$id || $row['delivered_at']!==null
                    || $row['lease_token']!==($this->params[':token']??null)) continue;
                $row['delivered_at']=(string)$this->params[':d'];
                $row['attempts']=(int)$row['attempts']+1;
                $row['last_error']=null;$row['next_attempt_at']=null;
                $row['lease_token']=null;$row['lease_expires_at']=null;
                $this->affected++;
            }
            unset($row);
        } elseif (str_starts_with($this->sql,'UPDATE outbox_events SET attempts=')) {
            foreach ($this->memory->rows as &$row) {
                if ((int)$row['id']!==$id || $row['delivered_at']!==null
                    || $row['lease_token']!==($this->params[':token']??null)) continue;
                $row['attempts']=(int)$row['attempts']+1;
                $row['last_error']=(string)$this->params[':e'];
                $row['next_attempt_at']=(string)$this->params[':n'];
                $row['lease_token']=null;$row['lease_expires_at']=null;
                $this->affected++;
            }
            unset($row);
        } elseif (str_starts_with($this->sql,'UPDATE outbox_events SET lease_token=NULL')) {
            foreach ($this->memory->rows as &$row) {
                if ((int)$row['id']!==$id || $row['delivered_at']!==null
                    || $row['lease_token']!==($this->params[':token']??null)) continue;
                $row['lease_token']=null;$row['lease_expires_at']=null;
                $this->affected++;
            }
            unset($row);
        }
        return true;
    }
    public function rowCount():int { return $this->affected; }
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT, mixed ...$args):array {
        if (!str_starts_with($this->sql,'SELECT * FROM outbox_events')) return [];
        $now=(string)($this->params[':now']??'');
        $rows=array_values(array_filter($this->memory->rows,static fn(array $r):bool =>
            $r['delivered_at']===null &&
            ($r['next_attempt_at']===null || (string)$r['next_attempt_at']<=$now) &&
            ($r['lease_token']===null || $r['lease_expires_at']===null || (string)$r['lease_expires_at']<=$now)
        ));
        usort($rows,static fn(array $a,array $b):int => (int)$a['id']<=>(int)$b['id']);
        if (preg_match('/LIMIT\s+(\d+)/i',$this->sql,$m)) $rows=array_slice($rows,0,(int)$m[1]);
        return $rows;
    }
}

final class MemoryWebhookPdo extends PDO {
    public array $rows=[];
    public function __construct(array $rows) {
        $this->rows=array_map(static fn(array $row):array => $row+['lease_token'=>null,'lease_expires_at'=>null],$rows);
    }
    public function prepare(string $query,array $options=[]):PDOStatement|false {
        return new MemoryWebhookStatement($this,$query);
    }
}

final class NetworkSuite {
    private int $passed = 0;
    private int $failed = 0;
    public function run(string $name, callable $fn): void {
        try { $fn($this); $this->passed++; echo "PASS  {$name}\n"; }
        catch (Throwable $e) { $this->failed++; echo "FAIL  {$name}\n      {$e->getMessage()}\n"; }
    }
    public function same(mixed $expected, mixed $actual, string $message=''): void {
        if ($expected !== $actual) throw new RuntimeException(($message ? $message . ' — ' : '') . 'expected ' . var_export($expected,true) . ', got ' . var_export($actual,true));
    }
    public function true(mixed $actual, string $message=''): void { $this->same(true, $actual, $message); }
    public function finish(): int { echo "\n{$this->passed} passed, {$this->failed} failed\n"; return $this->failed ? 1 : 0; }
}

function free_port(): int {
    $s = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($s === false) throw new RuntimeException('Could not allocate local test port: ' . $errstr);
    $name = stream_socket_get_name($s, false); fclose($s);
    return (int) substr((string) $name, strrpos((string) $name, ':') + 1);
}
function start_server(int $port, string $router, string $log): array {
    $cmd = [PHP_BINARY, '-S', '127.0.0.1:' . $port, $router];
    $desc = [0=>['file','/dev/null','r'],1=>['file',$log,'a'],2=>['file',$log,'a']];
    $proc = proc_open($cmd, $desc, $pipes, dirname($router));
    if (!is_resource($proc)) throw new RuntimeException('Could not start local PHP server.');
    return [$proc, $pipes];
}
function wait_http(string $url): void {
    $deadline = microtime(true) + 5.0;
    do {
        $ctx = stream_context_create(['http'=>['timeout'=>0.25,'ignore_errors'=>true]]);
        if (@file_get_contents($url, false, $ctx) !== false) return;
        usleep(50000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('Local HTTP server did not become ready: ' . $url);
}
function stop_server($proc): void { if (is_resource($proc)) { @proc_terminate($proc); @proc_close($proc); } }

$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/cpc-network-' . bin2hex(random_bytes(5));
mkdir($tmp, 0700, true);
$secret = '0123456789abcdef0123456789abcdef';
putenv('SMOKE_STATE_DIR=' . $tmp);
putenv('SMOKE_WEBHOOK_SECRET=' . $secret);
file_put_contents($tmp . '/failures_remaining', '1');
$providerPort = free_port();
$webhookPort = free_port();
[$provider] = start_server($providerPort, $root . '/runtime/tests/smoke/mock-tron-router.php', $tmp . '/provider.log');
[$receiver] = start_server($webhookPort, $root . '/runtime/tests/smoke/webhook-receiver-router.php', $tmp . '/webhook.log');

try {
    wait_http('http://127.0.0.1:' . $providerPort . '/health');
    wait_http('http://127.0.0.1:' . $webhookPort . '/health');
    $s = new NetworkSuite();

    $s->run('Stream HTTP client returns 302 instead of following redirect', function($t) use ($providerPort) {
        $r=(new StreamHttpClient())->get('http://127.0.0.1:' . $providerPort . '/redirect-health');
        $t->same(302,$r->statusCode);
        $t->true(str_contains($r->body,'redirect'));
    });

    $s->run('real HTTP client verifies TRON fixture provider over a socket', function($t) use ($providerPort) {
        $verifier = new TronGridUsdtVerifier(
            new StreamHttpClient(),
            new TronNetworkConfig('http://127.0.0.1:' . $providerPort, 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t')
        );
        $r = $verifier->verify(new VerificationRequest(
            str_repeat('a',64),
            '412222222222222222222222222222222222222222',
            '12500000',
            gmdate('Y-m-d H:i:s', time() - 60)
        ))->toArray();
        $t->same(true, $r['ok']);
        $t->same('12500000', $r['amount_raw']);
    });

    $pdo = new MemoryWebhookPdo([[
        'id'=>1,
        'event_name'=>'payment.confirmed',
        'payload_json'=>json_encode(['payment_id'=>'pay_network'], JSON_THROW_ON_ERROR),
        'occurred_at'=>gmdate(DATE_ATOM),
        'delivered_at'=>null,
        'attempts'=>0,
        'last_error'=>null,
        'next_attempt_at'=>null,
    ]]);
    $config = new RuntimeConfig('/tmp/unused.sqlite','/tmp/unused-locks',$secret,false,'http://127.0.0.1:' . $providerPort,'','TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t','http://127.0.0.1:' . $webhookPort . '/hook',$secret,2);
    $dispatcher = new WebhookDispatcher($pdo, $config);

    $s->run('real webhook HTTP failure schedules durable-style retry state', function($t) use ($dispatcher,$pdo) {
        $stats = $dispatcher->run(10);
        $t->same(1, $stats['failed']);
        $t->same(1, $pdo->rows[0]['attempts']);
        $t->same('HTTP 500', $pdo->rows[0]['last_error']);
        $t->true(is_string($pdo->rows[0]['next_attempt_at']) && $pdo->rows[0]['next_attempt_at'] !== '');
    });

    $s->run('webhook retry recovers and receiver validates HMAC signature', function($t) use ($dispatcher,$pdo,$webhookPort) {
        $pdo->rows[0]['next_attempt_at'] = null;
        $stats = $dispatcher->run(10);
        $t->same(1, $stats['delivered']);
        $t->same(2, $pdo->rows[0]['attempts']);
        $t->true($pdo->rows[0]['delivered_at'] !== null);
        $received = json_decode((string) file_get_contents('http://127.0.0.1:' . $webhookPort . '/received'), true, 64, JSON_THROW_ON_ERROR);
        $t->same(2, count($received['requests'] ?? []));
        foreach ($received['requests'] as $row) $t->same(true, $row['valid_signature']);
        $t->same('payment.confirmed', $received['requests'][1]['event']);
        $t->same('1', $received['requests'][1]['id']);
    });

    $s->run('webhook dispatcher treats redirect as failure and never forwards signed body', function($t) use ($webhookPort,$secret) {
        $redirectPdo = new MemoryWebhookPdo([[
            'id'=>2,
            'event_name'=>'payment.confirmed',
            'payload_json'=>json_encode(['payment_id'=>'pay_redirect'], JSON_THROW_ON_ERROR),
            'occurred_at'=>gmdate(DATE_ATOM),
            'delivered_at'=>null,
            'attempts'=>0,
            'last_error'=>null,
            'next_attempt_at'=>null,
        ]]);
        $redirectConfig = new RuntimeConfig(
            '/tmp/unused.sqlite','/tmp/unused-locks',$secret,false,
            'http://127.0.0.1:1','','TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t',
            'http://127.0.0.1:' . $webhookPort . '/redirect-hook',$secret,2
        );
        $stats=(new WebhookDispatcher($redirectPdo,$redirectConfig))->run(10);
        $t->same(1,$stats['failed']);
        $t->same('HTTP 302',$redirectPdo->rows[0]['last_error']);
        $received = json_decode((string) file_get_contents('http://127.0.0.1:' . $webhookPort . '/received'), true, 64, JSON_THROW_ON_ERROR);
        $t->same(2,count($received['requests'] ?? []));
    });

    exit($s->finish());
} finally {
    stop_server($provider);
    stop_server($receiver);
}
