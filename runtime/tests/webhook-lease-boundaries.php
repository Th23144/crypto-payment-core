<?php
/** Local SQLite migration race and stale batch retry fixture. No external HTTP. */
require_once dirname(__DIR__).'/autoload.php';
use CryptoPaymentRuntime\Database\SqliteDatabase;
use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Webhook\WebhookDispatcher;

function boundaryCheck(bool $ok,string $label):void {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS  {$label}\n";
}
if (!extension_loaded('pdo_sqlite')) throw new RuntimeException('pdo_sqlite required');
if (($argv[1]??'')==='migrate-child') {
    $db=new SqliteDatabase($argv[2]);
    file_put_contents($argv[3],'ready');
    $deadline=microtime(true)+10;
    while (!is_file($argv[4])) {
        if (microtime(true)>$deadline) throw new RuntimeException('migration start barrier timeout');
        usleep(10000);
    }
    $db->migrate();
    exit(0);
}
function boundaryProc(array $cmd,string $log,?array $env=null) {
    $p=proc_open($cmd,[0=>['file','/dev/null','r'],1=>['file',$log,'a'],2=>['file',$log,'a']],$pipes,null,$env);
    if (!is_resource($p)) throw new RuntimeException('could not start child');
    return $p;
}
function boundaryWait(array $files):void {
    $deadline=microtime(true)+10;
    while (array_filter($files,static fn($f)=>!is_file($f))) {
        if (microtime(true)>$deadline) throw new RuntimeException('child readiness timeout');
        usleep(10000);
    }
}
$dir=sys_get_temp_dir().'/cpc-webhook-boundaries-'.bin2hex(random_bytes(8));
mkdir($dir,0700,true);
$path=$dir.'/db.sqlite';$children=[];$server=null;
try {
    $db=new SqliteDatabase($path);$db->migrate();
    // Preserve one old event across a simultaneous upgrade from the legacy schema.
    $db->pdo->exec('DROP TABLE outbox_events');
    $db->pdo->exec("CREATE TABLE outbox_events(id INTEGER PRIMARY KEY AUTOINCREMENT,event_name TEXT NOT NULL,payload_json TEXT NOT NULL,occurred_at TEXT NOT NULL,delivered_at TEXT NULL,attempts INTEGER NOT NULL DEFAULT 0,last_error TEXT NULL,next_attempt_at TEXT NULL)");
    $db->pdo->exec("INSERT INTO outbox_events(event_name,payload_json,occurred_at,delivered_at,attempts) VALUES('payment.confirmed','{}','2020-01-01','2020-01-02',2)");
    unset($db);
    $ready=[];$start=$dir.'/go';
    for ($i=0;$i<4;$i++) {
        $ready[$i]=$dir.'/ready-'.$i;
        $children[$i]=boundaryProc([PHP_BINARY,__FILE__,'migrate-child',$path,$ready[$i],$start],$dir.'/migration-'.$i.'.log');
    }
    boundaryWait($ready);file_put_contents($start,'go');
    $codes=[];
    foreach ($children as $i=>$p) {$codes[$i]=proc_close($p);unset($children[$i]);}
    boundaryCheck($codes===[0,0,0,0],'four simultaneous legacy migration processes succeed');
    $db=new SqliteDatabase($path);$pdo=$db->pdo;
    $cols=array_column($pdo->query('PRAGMA table_info(outbox_events)')->fetchAll(),'name');
    boundaryCheck(count(array_keys($cols,'lease_token',true))===1 && count(array_keys($cols,'lease_expires_at',true))===1,'lease columns exist exactly once');
    $old=$pdo->query('SELECT * FROM outbox_events WHERE id=1')->fetch();
    boundaryCheck($old['payload_json']==='{}' && $old['delivered_at']==='2020-01-02' && (int)$old['attempts']===2 && $old['lease_token']===null,'legacy event preserved');
    $pdo->exec("INSERT INTO outbox_events(event_name,payload_json,occurred_at) VALUES('payment.confirmed','{}','2020-01-01'),('payment.confirmed','{}','2020-01-01')");
    $router=$dir.'/receiver.php';
    file_put_contents($router, <<<'ROUTER'
<?php
if (($_SERVER['REQUEST_URI']??'')==='/health') {echo 'ok';return;}
$body=file_get_contents('php://input');$event=json_decode($body,true,64,JSON_THROW_ON_ERROR);
file_put_contents(getenv('BOUNDARY_LOG'),$event['id']."\n",FILE_APPEND|LOCK_EX);
if ($event['id']==='2') {
    // Inject the durable state of an intervening failed attempt whose retry is due.
    // The active batch selected both events before this HTTP callback.
    $pdo=new PDO('sqlite:'.getenv('BOUNDARY_DB'),null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("UPDATE outbox_events SET attempts=1,last_error='HTTP 500',next_attempt_at='2000-01-01T00:00:00+00:00' WHERE id=3");
    http_response_code(204);
} else {http_response_code(500);}
ROUTER);
    $s=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);
    if ($s===false) throw new RuntimeException('port allocation failed');
    $addr=stream_socket_get_name($s,false);fclose($s);
    $env=array_merge(getenv(),['BOUNDARY_DB'=>$path,'BOUNDARY_LOG'=>$dir.'/requests']);
    $server=boundaryProc([PHP_BINARY,'-S',$addr,$router],$dir.'/server.log',$env);
    $url='http://'.$addr;$online=false;
    for($i=0;$i<100;$i++) {
        if (@file_get_contents($url.'/health')==='ok') {$online=true;break;}
        usleep(50000);
    }
    boundaryCheck($online,'local retry fixture ready');
    $secret=bin2hex(random_bytes(24));
    $config=new RuntimeConfig($path,$dir.'/locks',$secret,false,$url,'','fixture',$url.'/hook',$secret,2);
    $dispatcher=new WebhookDispatcher($pdo,$config);
    $stats=$dispatcher->run(10);
    boundaryCheck($stats['processed']===1 && $stats['delivered']===1,'stale batch snapshot skipped instead of claimed');
    boundaryCheck(file($dir.'/requests',FILE_IGNORE_NEW_LINES)===['2'],'no early delivery of changed event');
    $before=time();$stats=$dispatcher->run(10);$after=time();
    $row=$pdo->query('SELECT * FROM outbox_events WHERE id=3')->fetch();
    boundaryCheck($stats['failed']===1 && (int)$row['attempts']===2,'fresh batch records second failed attempt');
    $next=strtotime($row['next_attempt_at']);
    boundaryCheck($next>=$before+60 && $next<=$after+60,'second failure schedules 60 second backoff');
    boundaryCheck($row['lease_token']===null && $row['lease_expires_at']===null,'failed retry releases lease');
    boundaryCheck($dispatcher->run(10)['processed']===0,'immediate retry honors updated deadline');
    boundaryCheck($pdo->query('PRAGMA integrity_check')->fetchColumn()==='ok','boundary database integrity');
    echo "WEBHOOK LEASE BOUNDARIES PASSED\n";
} finally {
    foreach ($children as $p) if (is_resource($p)) {@proc_terminate($p);@proc_close($p);}
    if (is_resource($server)) {@proc_terminate($server);@proc_close($server);}
}
