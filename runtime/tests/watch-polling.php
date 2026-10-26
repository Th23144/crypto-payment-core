<?php
require_once dirname(__DIR__) . '/autoload.php';

use CryptoPaymentCore\Chain\IncomingTransferCandidate;
use CryptoPaymentCore\Chain\IncomingTransferPage;
use CryptoPaymentCore\Chain\IncomingTransferScan;
use CryptoPaymentCore\Contracts\IncomingTransferDiscovery;
use CryptoPaymentCore\Domain\Invoice\Invoice;
use CryptoPaymentCore\Domain\Payment\Payment;
use CryptoPaymentCore\Domain\Payment\TokenAmount;
use CryptoPaymentCore\Tron\TronNetworkConfig;
use CryptoPaymentRuntime\Asset\ConfiguredAssetRegistry;
use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Database\SqliteDatabase;
use CryptoPaymentRuntime\Discovery\SqliteIncomingTransferCorrelator;
use CryptoPaymentRuntime\Discovery\SqliteWatchStore;
use CryptoPaymentRuntime\Discovery\WatchOnlyPollingService;
use CryptoPaymentRuntime\ReceivingAddress\SqliteReceivingAddressStore;
use CryptoPaymentRuntime\Repository\SqlitePaymentRepository;

if (!extension_loaded('pdo_sqlite')) {
    echo "SKIP  Watch-only real SQLite tests: pdo_sqlite not present\n";
    exit(0);
}

final class WatchFixtureDiscovery implements IncomingTransferDiscovery {
    public array $responses = array();
    public array $queries = array();
    public function scan(IncomingTransferScan $query):IncomingTransferPage {
        $this->queries[]=$query;
        if (!$this->responses)throw new RuntimeException('Mock response queue exhausted');
        $next=array_shift($this->responses);
        if ($next instanceof Throwable)throw $next;
        return $next;
    }
}

final class WatchTests {
    private int $ok=0;
    private int $bad=0;
    public function test(string $name,callable $fn):void {
        try { $fn($this);$this->ok++;echo "PASS  {$name}\n"; }
        catch (Throwable $e) {$this->bad++;echo "FAIL  {$name} {$e->getMessage()}\n";}
    }
    public function eq($x,$y):void {
        if($x!==$y)throw new RuntimeException('expected '.var_export($x,true).' got '.var_export($y,true));
    }
    public function yes(bool $bool):void {$this->eq(true,$bool);}
    public function done():int {echo "{$this->ok} passed, {$this->bad} failed\n";return $this->bad?1:0;}
}
function watchFixture(bool $assign=true):array {
    $config=new RuntimeConfig(':memory:','/tmp/cpc-watch-fixture-lock',str_repeat('a',32),
        false,'https://api.trongrid.io','','TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t','','');
    $db=new SqliteDatabase(':memory:');$db->migrate();
    $assets=new ConfiguredAssetRegistry($config);
    $repo=new SqlitePaymentRepository($db->pdo);
    $addresses=new SqliteReceivingAddressStore($db->pdo,$assets);
    $contract=new TronNetworkConfig($config->tronApiBase,$config->tronUsdtContract);
    $source=new WatchFixtureDiscovery();
    $store=new SqliteWatchStore($db->pdo);
    $correlator=new SqliteIncomingTransferCorrelator($db->pdo,$assets);
    $poller=new WatchOnlyPollingService($store,$correlator,$source,$contract);
    if($assign)watchPayment($repo,$addresses,$assets->find('TRON','USDT')->fingerprint(),'a',
        '412222222222222222222222222222222222222222');
    return compact('db','assets','repo','addresses','source','store','correlator','poller','contract');
}
function watchPayment(SqlitePaymentRepository $repo,SqliteReceivingAddressStore $addresses,
                      string $fingerprint,string $id,string $address):void {
    $start=new DateTimeImmutable('2026-09-20 00:00:00 UTC');
    $invoice=new Invoice('inv_'.$id,'TRON',new TokenAmount('USDT','12500000',6),
        $address,'USD','12.50',$start,'waiting_payment',
        null,null,null,null,null,$fingerprint,false,
        new DateTimeImmutable('2026-09-20 02:30:00 UTC'));
    $repo->save(new Payment('pay_'.$id,'order_'.$id,$invoice));
    $addresses->register('TRON','USDT','mainnet',$address,null,$start);
    if($addresses->reserve('TRON','USDT','mainnet','pay_'.$id,$start)===null)
        throw new RuntimeException('Fixture address was not assigned');
}
function watchedCandidate(string $hashChar='a',string $from='411111111111111111111111111111111111111111',?int $atMilliseconds=null):IncomingTransferCandidate {
    return new IncomingTransferCandidate('TRON','USDT',str_repeat($hashChar,64),$from,
        '412222222222222222222222222222222222222222',
        '41a614f803b6fd780986a42c78ec9c7f77e6ded13c',
        '12500000',$atMilliseconds??strtotime('2026-09-20 00:10:00 UTC')*1000);
}
function watchNow():DateTimeImmutable {return new DateTimeImmutable('2026-09-20 02:20:00 UTC');}
function watchCounts(array $f):array {
    return array(
        'observed'=>(int)$f['db']->pdo->query('SELECT COUNT(*) FROM watch_observations')->fetchColumn(),
        'payments'=>(int)$f['db']->pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn(),
        'transactions'=>(int)$f['db']->pdo->query('SELECT COUNT(*) FROM transactions')->fetchColumn(),
        'outbox'=>(int)$f['db']->pdo->query('SELECT COUNT(*) FROM outbox_events')->fetchColumn()
    );
}
function watchState(array $f):array {
    $row=$f['db']->pdo->query('SELECT * FROM watch_scan_state LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    if(!is_array($row))throw new RuntimeException('No durable watch checkpoint');
    return $row;
}

$t=new WatchTests();
$t->test('scanner never polls a wallet unless a payment has an exclusive assigned address',function($t){
    $f=watchFixture(false);
    $f['source']->responses[]=new IncomingTransferPage(array(),null);
    $s=$f['poller']->run(watchNow());
    $t->eq(0,$s['targets']);$t->eq(0,count($f['source']->queries));
    $t->eq(0,watchCounts($f)['payments']);
});
$t->test('one-page scan persists candidate and watermark without settling',function($t){
    $f=watchFixture();$f['source']->responses[]=new IncomingTransferPage(array(watchedCandidate()),null);
    $before=watchCounts($f);
    $s=$f['poller']->run(watchNow(),1,1);
    $t->eq(1,$s['pages']);$t->eq(1,$s['observed']);$t->eq(0,$s['errors']);
    $t->eq(1,watchCounts($f)['observed']);
    $t->eq($before['payments'],watchCounts($f)['payments']);
    $t->eq($before['transactions'],watchCounts($f)['transactions']);
    $t->eq($before['outbox'],watchCounts($f)['outbox']);
    $t->eq('waiting_payment',$f['repo']->findById('pay_a')->status());
    $row=$f['db']->pdo->query('SELECT correlation_status,matched_payment_id FROM watch_observations')->fetch(PDO::FETCH_ASSOC);
    $t->eq('matched_pending_verification',$row['correlation_status']);
    $t->eq('pay_a',$row['matched_payment_id']);
    $t->eq(null,watchState($f)['next_cursor']);
    $t->eq((int)$f['source']->queries[0]->untilMilliseconds,(int)watchState($f)['completed_until_ms']);
});
$t->test('unfinished page fingerprint and observations survive service reconstruction',function($t){
    $f=watchFixture();
    $f['source']->responses[]=new IncomingTransferPage(array(watchedCandidate()),'page-2');
    $a=$f['poller']->run(watchNow(),1,1);
    $t->eq(1,$a['observed']);$t->eq(null,watchState($f)['completed_until_ms']);
    $t->eq('page-2',watchState($f)['next_cursor']);
    $f['source']->responses[]=new IncomingTransferPage(array(),null);
    $restart=new WatchOnlyPollingService(new SqliteWatchStore($f['db']->pdo),
        new SqliteIncomingTransferCorrelator($f['db']->pdo,$f['assets']),
        $f['source'],$f['contract']);
    $b=$restart->run(watchNow(),1,1);
    $t->eq(1,$b['pages']);$t->eq(0,$b['errors']);
    $t->eq('page-2',$f['source']->queries[1]->cursor);
    $t->eq($f['source']->queries[0]->sinceMilliseconds,$f['source']->queries[1]->sinceMilliseconds);
    $t->eq($f['source']->queries[0]->untilMilliseconds,$f['source']->queries[1]->untilMilliseconds);
    $t->eq(1,watchCounts($f)['observed']);
    $t->eq(null,watchState($f)['next_cursor']);
});
$t->test('provider failure does not advance previously committed cursor',function($t){
    $f=watchFixture();
    $f['source']->responses[]=new IncomingTransferPage(array(watchedCandidate()),'cursor-a');
    $f['poller']->run(watchNow(),1,1);
    $f['source']->responses[]=new RuntimeException('synthetic provider 429');
    $s=$f['poller']->run(watchNow(),1,1);
    $t->eq(1,$s['errors']);$t->eq(0,$s['pages']);
    $t->eq('cursor-a',watchState($f)['next_cursor']);
    $t->eq(1,watchCounts($f)['observed']);
});
$t->test('completed window advances with five minute overlap and idempotent duplicate',function($t){
    $f=watchFixture();
    $overlapTime=strtotime('2026-09-20 00:56:00 UTC')*1000;
    $f['source']->responses[]=new IncomingTransferPage(array(watchedCandidate('a', '411111111111111111111111111111111111111111',$overlapTime)),null);
    $f['poller']->run(watchNow(),1,1);
    $first=$f['source']->queries[0];
    $f['source']->responses[]=new IncomingTransferPage(array(watchedCandidate('a', '411111111111111111111111111111111111111111',$overlapTime)),null);
    $s=$f['poller']->run(watchNow(),1,1);
    $second=$f['source']->queries[1];
    $t->eq($first->untilMilliseconds-300000,$second->sinceMilliseconds);
    $t->eq(1,$s['duplicates']);$t->eq(0,$s['observed']);
    $t->eq(1,watchCounts($f)['observed']);
    $t->eq(0,watchCounts($f)['transactions']);
});
$t->test('distinct events sharing transaction hash are downgraded to manual review across pages',function($t){
    $f=watchFixture();
    $f['source']->responses[]=new IncomingTransferPage(array(watchedCandidate()),'cursor-b');
    $f['poller']->run(watchNow(),1,1);
    $f['source']->responses[]=new IncomingTransferPage(array(watchedCandidate('a','413333333333333333333333333333333333333333')),null);
    $stats=$f['poller']->run(watchNow(),1,1);
    $t->eq(1,$stats['ambiguous']);
    $rows=$f['db']->pdo->query('SELECT correlation_status,matched_payment_id FROM watch_observations')->fetchAll(PDO::FETCH_ASSOC);
    $t->eq(2,count($rows));
    foreach($rows as $row){$t->eq('manual_review',$row['correlation_status']);$t->eq(null,$row['matched_payment_id']);}
});
$t->test('failed page write atomically rolls back newly introduced observation and checkpoint',function($t){
    $f=watchFixture();$f['source']->responses[]=new IncomingTransferPage(array(
        watchedCandidate(),watchedCandidate('b','413333333333333333333333333333333333333333')
    ),null);
    // Inject invalid scope candidate: page transport mock is intentionally
    // adversarial; the second row must roll back the first row and cursor.
    $f['source']->responses[0]=new IncomingTransferPage(array(
        watchedCandidate(),
        new IncomingTransferCandidate('TRON_NILE','USDT',str_repeat('b',64),
            '413333333333333333333333333333333333333333',
            '412222222222222222222222222222222222222222',
            '41a614f803b6fd780986a42c78ec9c7f77e6ded13c','12500000',
            strtotime('2026-09-20 00:10:00 UTC')*1000)
    ),null);
    $s=$f['poller']->run(watchNow(),1,1);
    $t->eq(1,$s['errors']);$t->eq(0,$s['pages']);
    $t->eq(0,watchCounts($f)['observed']);
    $t->eq(0,(int)$f['db']->pdo->query('SELECT COUNT(*) FROM watch_scan_state')->fetchColumn());
    $t->eq(false,$f['db']->pdo->inTransaction());
    // A failed page must release its write reservation so the same long-lived
    // connection can retry and commit a later valid provider page.
    $f['source']->responses[]=new IncomingTransferPage(array(watchedCandidate()),null);
    $retry=$f['poller']->run(watchNow(),1,1);
    $t->eq(0,$retry['errors']);$t->eq(1,$retry['pages']);$t->eq(1,$retry['observed']);
    $t->eq(1,watchCounts($f)['observed']);
    $t->eq(false,$f['db']->pdo->inTransaction());
});
$t->test('checkpoint concurrent update causes full rollback instead of silently losing pages',function($t){
    $f=watchFixture();$f['source']->responses[]=new IncomingTransferPage(array(),null);
    $f['poller']->run(watchNow(),1,1);
    $state=watchState($f);
    $scope=(string)$state['scope_id'];
    $wrong=$state;$wrong['completed_until_ms']=(int)$wrong['completed_until_ms']-1;
    $identity=array_intersect_key($state,array_flip(array(
        'chain_code','token_code','network_code','receiver_hex','contract_hex','provider_base'
    )));
    $query=new IncomingTransferScan('TRON','USDT',(string)$state['receiver_hex'],
        (int)$state['window_start_ms'],(int)$state['window_end_ms'],100);
    $threw=false;
    try{$f['store']->commitPage($scope,$identity,$wrong,$query,
        new IncomingTransferPage(array(watchedCandidate()),null),
        array(array('status'=>'manual_review','reason'=>'manual_test','payment_id'=>null)),
        watchNow());
    }catch(RuntimeException $e){$threw=true;}
    $t->yes($threw);
    $t->eq(0,watchCounts($f)['observed']);
    $t->eq($state,watchState($f));
});
$t->test('fairness processes previously unscanned address before repeatedly polling first address',function($t){
    $f=watchFixture();
    watchPayment($f['repo'],$f['addresses'],$f['assets']->find('TRON','USDT')->fingerprint(),
        'b','413333333333333333333333333333333333333333');
    $f['source']->responses[]=new IncomingTransferPage(array(),null);
    $f['poller']->run(watchNow(),1,1);
    $f['source']->responses[]=new IncomingTransferPage(array(),null);
    $f['poller']->run(watchNow(),1,1);
    $t->eq(2,(int)$f['db']->pdo->query('SELECT COUNT(*) FROM watch_scan_state')->fetchColumn());
    $t->eq(0,watchCounts($f)['transactions']);
});
exit($t->done());
