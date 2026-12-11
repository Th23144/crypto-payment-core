<?php
/** Real SQLite + independent PHP processes; local HTTP fixture only (no blockchain/funds). */
require_once dirname(__DIR__) . '/autoload.php';

use CryptoPaymentRuntime\Database\SqliteDatabase;

if (!extension_loaded('pdo_sqlite')) {
    fwrite(STDERR,"FAIL: pdo_sqlite is mandatory for webhook lease acceptance.\n");
    exit(1);
}
function leaseCheck(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS  {$label}\n";
}
function tempSocketPort(): int {
    $s=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);
    if ($s===false) throw new RuntimeException('Cannot reserve local test port');
    $name=(string)stream_socket_get_name($s,false);
    fclose($s);
    return (int)substr($name,strrpos($name,':')+1);
}
function startLeaseProcess(array $cmd, array $env, string $stdout, string $stderr) {
    $proc=proc_open($cmd,[0=>['file',PHP_OS_FAMILY==='Windows'?'NUL':'/dev/null','r'],
        1=>['file',$stdout,'w'],2=>['file',$stderr,'w']],$pipes,null,$env);
    if (!is_resource($proc)) throw new RuntimeException('Could not start test process');
    return $proc;
}
function waitForFile(string $path, int $seconds=10): void {
    $deadline=microtime(true)+$seconds;
    do {
        if (is_file($path)) return;
        usleep(20000);
    } while (microtime(true)<$deadline);
    throw new RuntimeException('Timed out waiting for local fixture marker');
}

$dir=sys_get_temp_dir().'/cpc-webhook-lease-'.bin2hex(random_bytes(8));
if (!mkdir($dir,0700,true)) throw new RuntimeException('Failed to create disposable test directory');
$dbPath=$dir.'/payments.sqlite';
$secret=bin2hex(random_bytes(24));
$db=new SqliteDatabase($dbPath);
// Historical outbox migration: database existed before lease columns.
$db->pdo->exec('CREATE TABLE outbox_events (
 id INTEGER PRIMARY KEY AUTOINCREMENT, event_name TEXT NOT NULL,
 payload_json TEXT NOT NULL, occurred_at TEXT NOT NULL,
 delivered_at TEXT NULL, attempts INTEGER NOT NULL DEFAULT 0,
 last_error TEXT NULL, next_attempt_at TEXT NULL)');
$db->migrate();
$names=array_column($db->pdo->query('PRAGMA table_info(outbox_events)')->fetchAll(),'name');
leaseCheck(in_array('lease_token',$names,true)&&in_array('lease_expires_at',$names,true),
    'existing outbox migrated to lease-enabled schema');
$db->migrate();
$namesAfterRetry=array_column($db->pdo->query('PRAGMA table_info(outbox_events)')->fetchAll(),'name');
leaseCheck(count(array_filter($namesAfterRetry,static fn($v)=>$v==='lease_token'))===1
    && count(array_filter($namesAfterRetry,static fn($v)=>$v==='lease_expires_at'))===1,
    'repeated database migration remains idempotent');
$pdo=$db->pdo;
$insert=$pdo->prepare('INSERT INTO outbox_events(event_name,payload_json,occurred_at) VALUES(:e,:p,:t)');
$insert->execute([':e'=>'payment.confirmed',':p'=>'{"payment_id":"race_1"}',':t'=>gmdate(DATE_ATOM)]);
$raceId=(int)$pdo->lastInsertId();

// We generate this receiver script outside the application checkout. It deliberately
// pauses the first HTTP response AFTER persisting receipt, holding worker A in post().
$router=$dir.'/receiver.php';
file_put_contents($router, <<<'RECEIVER'
<?php
$dir=getenv('LEASE_TEST_DIR');
$path=parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH);
if ($path==='/health') {http_response_code(200);echo 'ok';return;}
if ($path!=='/hook' || $_SERVER['REQUEST_METHOD']!=='POST') {http_response_code(404);return;}
$body=file_get_contents('php://input')?:'';
$ts=$_SERVER['HTTP_X_CRYPTOPAY_TIMESTAMP']??'';
$sig=$_SERVER['HTTP_X_CRYPTOPAY_SIGNATURE']??'';
$valid=ctype_digit($ts) && abs(time()-(int)$ts)<=300 &&
  hash_equals('v1='.hash_hmac('sha256',$ts.'.'.$body,getenv('CPC_WEBHOOK_SECRET')),$sig);
if (!$valid) {http_response_code(401);return;}
file_put_contents($dir.'/requests.jsonl',json_encode(['sha'=>hash('sha256',$body)]) . "\n",FILE_APPEND|LOCK_EX);
if (!is_file($dir.'/first-hit')) {
    file_put_contents($dir.'/first-hit','1');
    sleep(6);
}
http_response_code(204);
RECEIVER);
$port=tempSocketPort();
$env=array_merge(getenv(),[
  'LEASE_TEST_DIR'=>$dir,
  'CPC_DATABASE_PATH'=>$dbPath,
  'CPC_LOCK_DIR'=>$dir.'/locks',
  'CPC_API_KEY'=>$secret,
  'CPC_WEBHOOK_SECRET'=>$secret,
  'CPC_WEBHOOK_URL'=>'http://127.0.0.1:'.$port.'/hook',
  'CPC_WEBHOOK_TIMEOUT_SECONDS'=>'10',
]);
$server=null;$first=null;$second=null;
try {
    $server=startLeaseProcess([PHP_BINARY,'-S','127.0.0.1:'.$port,$router],$env,$dir.'/server.out',$dir.'/server.err');
    $ready=false;
    for($i=0;$i<100;$i++) {
        $ctx=stream_context_create(['http'=>['timeout'=>0.15,'ignore_errors'=>true]]);
        if (@file_get_contents('http://127.0.0.1:'.$port.'/health',false,$ctx)==='ok'){$ready=true;break;}
        usleep(50000);
    }
    leaseCheck($ready,'local synthetic receiver started');
    $worker=[PHP_BINARY,dirname(__DIR__).'/bin/dispatch-webhooks.php','1'];
    $first=startLeaseProcess($worker,$env,$dir.'/first.out',$dir.'/first.err');
    waitForFile($dir.'/first-hit');
    $second=startLeaseProcess($worker,$env,$dir.'/second.out',$dir.'/second.err');
    $secondExit=proc_close($second);$second=null;
    leaseCheck($secondExit===0,'second independent worker exits normally');
    leaseCheck((proc_get_status($first)['running']??false)===true,
        'second worker completed while first HTTP response was held');
    $firstExit=proc_close($first);$first=null;
    leaseCheck($firstExit===0,'first independent worker exits normally');
    $a=json_decode((string)file_get_contents($dir.'/first.out'),true,64,JSON_THROW_ON_ERROR);
    $b=json_decode((string)file_get_contents($dir.'/second.out'),true,64,JSON_THROW_ON_ERROR);
    leaseCheck(($a['delivered']??-1)===1 && ($b['delivered']??-1)===0 && ($b['processed']??-1)===0,
        'only the lease owner dispatches the concurrent event');
    $requests=file($dir.'/requests.jsonl',FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES)?:[];
    leaseCheck(count($requests)===1,'receiver records exactly one HTTP request during overlapping workers');
    $row=$pdo->query('SELECT * FROM outbox_events WHERE id='.$raceId)->fetch();
    leaseCheck($row['delivered_at']!==null && (int)$row['attempts']===1
        && $row['lease_token']===null && $row['lease_expires_at']===null,
        'acknowledgement clears lease and persists one attempt');

    // Simulate a dead worker; a fresh worker must recover the event after expiry.
    $insert->execute([':e'=>'payment.confirmed',':p'=>'{"payment_id":"crash_1"}',':t'=>gmdate(DATE_ATOM)]);
    $crashId=(int)$pdo->lastInsertId();
    $pdo->exec("UPDATE outbox_events SET lease_token='dead-worker', lease_expires_at='2000-01-01T00:00:00+00:00' WHERE id={$crashId}");
    $crash=startLeaseProcess($worker,$env,$dir.'/crash.out',$dir.'/crash.err');
    leaseCheck(proc_close($crash)===0,'expired crashed-worker lease can be recovered');
    $r=$pdo->query('SELECT * FROM outbox_events WHERE id='.$crashId)->fetch();
    leaseCheck($r['delivered_at']!==null && (int)$r['attempts']===1,'reclaimed event is durably delivered');

    // An unexpired owner must not be stolen. Fencing prevents an old owner
    // from later overwriting a new owner's acknowledgement or lease.
    $insert->execute([':e'=>'payment.confirmed',':p'=>'{"payment_id":"lease_held"}',':t'=>gmdate(DATE_ATOM)]);
    $holdId=(int)$pdo->lastInsertId();
    $pdo->prepare('UPDATE outbox_events SET lease_token=:t,lease_expires_at=:e WHERE id=:id')
        ->execute([':t'=>'owner-one',':e'=>gmdate(DATE_ATOM,time()+3600),':id'=>$holdId]);
    $held=startLeaseProcess($worker,$env,$dir.'/held.out',$dir.'/held.err');
    leaseCheck(proc_close($held)===0,'active lease does not prevent worker from completing');
    leaseCheck($pdo->query('SELECT delivered_at FROM outbox_events WHERE id='.$holdId)->fetchColumn()===null,
        'unexpired lease protects event from competing worker');
    $pdo->prepare('UPDATE outbox_events SET lease_token=:t,lease_expires_at=:e WHERE id=:id')
        ->execute([':t'=>'owner-two',':e'=>gmdate(DATE_ATOM,time()+3600),':id'=>$holdId]);
    $stale=$pdo->prepare('UPDATE outbox_events SET delivered_at=:d,lease_token=NULL,lease_expires_at=NULL WHERE id=:id AND lease_token=:t AND delivered_at IS NULL');
    $stale->execute([':d'=>gmdate(DATE_ATOM),':id'=>$holdId,':t'=>'owner-one']);
    leaseCheck($stale->rowCount()===0,'stale owner cannot acknowledge a successor lease');
    $same=$pdo->query('SELECT lease_token,delivered_at FROM outbox_events WHERE id='.$holdId)->fetch();
    leaseCheck($same['lease_token']==='owner-two' && $same['delivered_at']===null,'fenced state remains unchanged');
    leaseCheck($pdo->query('PRAGMA integrity_check')->fetchColumn()==='ok','SQLite remains consistent');
    echo "WEBHOOK LEASE CONCURRENCY PASSED\n";
} finally {
    foreach ([$first,$second,$server] as $p) if (is_resource($p)) { @proc_terminate($p); @proc_close($p); }
    // Test evidence is deliberately retained on failure for debugging. On
    // success, this isolated /tmp tree can be cleaned externally.
}
