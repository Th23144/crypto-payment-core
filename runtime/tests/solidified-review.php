<?php
require_once dirname(__DIR__).'/autoload.php';

use CryptoPaymentCore\Chain\IncomingTransferCandidate;
use CryptoPaymentCore\Chain\IncomingTransferPage;
use CryptoPaymentCore\Chain\IncomingTransferScan;
use CryptoPaymentCore\Contracts\SolidifiedReceiptInspector;
use CryptoPaymentCore\Domain\Invoice\Invoice;
use CryptoPaymentCore\Domain\Payment\Payment;
use CryptoPaymentCore\Domain\Payment\TokenAmount;
use CryptoPaymentRuntime\Asset\ConfiguredAssetRegistry;
use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Database\SqliteDatabase;
use CryptoPaymentRuntime\Discovery\SqliteIncomingTransferCorrelator;
use CryptoPaymentRuntime\Discovery\SqliteWatchStore;
use CryptoPaymentRuntime\Discovery\WatchSolidifiedReviewService;
use CryptoPaymentRuntime\ReceivingAddress\SqliteReceivingAddressStore;
use CryptoPaymentRuntime\Repository\SqlitePaymentRepository;

if(!extension_loaded('pdo_sqlite')) {
    echo "SKIP  Solidified receipt review SQLite integration (pdo_sqlite unavailable)\n";
    exit(0);
}
final class SolidifiedReviewStub implements SolidifiedReceiptInspector {
    public array $responses=array(),$calls=array();
    public $beforeReturn=null;
    public function __construct(private readonly PDO $pdo){}
    public function inspect(IncomingTransferCandidate $candidate):array {
        if($this->pdo->inTransaction())throw new RuntimeException('Provider call happened in transaction');
        $this->calls[]=$candidate;
        if(is_callable($this->beforeReturn))($this->beforeReturn)();
        if(!$this->responses)throw new RuntimeException('Fixture inspector response missing');
        $r=array_shift($this->responses);
        if($r instanceof Throwable)throw $r;
        return $r;
    }
}
final class SolidifiedReviewSuite {
    private int $pass=0,$fail=0;
    public function run(string $name,callable $fn):void {
        try{$fn($this);$this->pass++;echo "PASS  $name\n";}
        catch(Throwable $e){$this->fail++;echo "FAIL  $name: {$e->getMessage()}\n";}
    }
    public function eq($expect,$actual):void {
        if($expect!==$actual)throw new RuntimeException('expected '.var_export($expect,true).', got '.var_export($actual,true));
    }
    public function finish():int {echo "{$this->pass} passed, {$this->fail} failed\n";return $this->fail?1:0;}
}
function solidifiedFixture():array {
    $cfg=new RuntimeConfig(':memory:','/tmp/cpc-solidified-review-fixture',str_repeat('a',32),
        false,'https://api.trongrid.io','','TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t','','');
    $db=new SqliteDatabase(':memory:');$db->migrate();
    $assets=new ConfiguredAssetRegistry($cfg);
    $start=new DateTimeImmutable('2026-09-20 00:00:00 UTC');
    $invoice=new Invoice('invoice-solid','TRON',new TokenAmount('USDT','12500000',6),
        '412222222222222222222222222222222222222222','USD','12.50',$start,'waiting_payment',
        null,null,null,null,null,$assets->find('TRON','USDT')->fingerprint(),
        false,new DateTimeImmutable('2026-09-20 00:30:00 UTC'));
    $repo=new SqlitePaymentRepository($db->pdo);
    $repo->save(new Payment('payment-solid','order-solid',$invoice));
    $inventory=new SqliteReceivingAddressStore($db->pdo,$assets);
    $inventory->register('TRON','USDT','mainnet',
        '412222222222222222222222222222222222222222',null,$start);
    if($inventory->reserve('TRON','USDT','mainnet','payment-solid',$start)===null)
        throw new RuntimeException('Missing fixture wallet assignment');
    $db->pdo->exec(
        "INSERT INTO watch_scan_state(scope_id,chain_code,token_code,network_code,receiver_hex,
         contract_hex,provider_base,window_start_ms,window_end_ms,next_cursor,completed_until_ms,updated_at)
         VALUES('scope-solid','TRON','USDT','mainnet','412222222222222222222222222222222222222222',
         '41a614f803b6fd780986a42c78ec9c7f77e6ded13c','https://api.trongrid.io',
         1790000000000,1790003600000,NULL,1790003600000,'2026-09-20T00:00:00+00:00')"
    );
    $db->pdo->prepare(
        "INSERT INTO watch_observations(event_id,scope_id,chain_code,token_code,transaction_hash,
         sender_hex,receiver_hex,contract_hex,amount_raw,block_timestamp_ms,
         correlation_status,correlation_reason,matched_payment_id,first_seen_at)
         VALUES('ob-solid','scope-solid','TRON','USDT',:hash,
         '411111111111111111111111111111111111111111',
         '412222222222222222222222222222222222222222',
         '41a614f803b6fd780986a42c78ec9c7f77e6ded13c','12500000',:time,
         'matched_pending_verification','fixture_match','payment-solid','2026-09-20T00:10:00+00:00')"
    )->execute(array(':hash'=>str_repeat('a',64),':time'=>strtotime('2026-09-20 00:10:00 UTC')*1000));
    $db->pdo->exec(
        "INSERT INTO watch_receipt_reviews(event_id,status,reason,inspected_payment_id,
         checked_at,attempts,next_attempt_at,verified_block_time)
         VALUES('ob-solid','verified_review_only','fixture','payment-solid',
         '2026-09-20T00:12:00+00:00',1,NULL,'2026-09-20T00:10:00+00:00')"
    );
    $inspector=new SolidifiedReviewStub($db->pdo);
    $service=new WatchSolidifiedReviewService(
        $db->pdo,new SqliteIncomingTransferCorrelator($db->pdo,$assets),$inspector
    );
    $store=new SqliteWatchStore($db->pdo);
    return compact('db','repo','assets','inventory','inspector','service','store');
}
function solidifiedNow():DateTimeImmutable {return new DateTimeImmutable('2026-09-20 00:20:00 UTC');}
function successSolidified():array {return array(
    'status'=>'solidified_review_only','reason'=>'complete_receipt_exact_match',
    'block_number'=>1234567,'block_time'=>'2026-09-20 00:10:00'
);}
function lastSolidified(PDO $pdo):?array {
    $q=$pdo->query("SELECT * FROM watch_solidified_reviews WHERE event_id='ob-solid'");
    $x=$q->fetch(PDO::FETCH_ASSOC);return is_array($x)?$x:null;
}
function assertReadOnly(SolidifiedReviewSuite $t,array $f):void {
    $t->eq('waiting_payment',$f['repo']->findById('payment-solid')->status());
    $t->eq(0,(int)$f['db']->pdo->query('SELECT COUNT(*) FROM transactions')->fetchColumn());
    $t->eq(0,(int)$f['db']->pdo->query('SELECT COUNT(*) FROM outbox_events')->fetchColumn());
}
$t=new SolidifiedReviewSuite();
$t->run('only a previous positive independent receipt enters solidified-state review',function($t){
    $f=solidifiedFixture();$f['inspector']->responses[]=successSolidified();
    $s=$f['service']->run(solidifiedNow());
    $t->eq(1,$s['solidified_review_only']);
    $t->eq('solidified_review_only',lastSolidified($f['db']->pdo)['status']);
    $t->eq('payment-solid',lastSolidified($f['db']->pdo)['inspected_payment_id']);
    $t->eq(1,count($f['inspector']->calls));
    assertReadOnly($t,$f);
});
$t->run('final-state review is idempotent and does not query second time',function($t){
    $f=solidifiedFixture();$f['inspector']->responses[]=successSolidified();
    $f['service']->run(solidifiedNow());
    $t->eq(0,$f['service']->run(solidifiedNow()->modify('+30 minutes'))['reviewed']);
    $t->eq(1,count($f['inspector']->calls));
});
$t->run('unverified initial receipt cannot enter solidified review',function($t){
    $f=solidifiedFixture();
    $f['db']->pdo->exec("UPDATE watch_receipt_reviews SET status='manual_review' WHERE event_id='ob-solid'");
    $t->eq(0,$f['service']->run(solidifiedNow())['reviewed']);
    $t->eq(0,count($f['inspector']->calls));
});
$t->run('full receipt with multiple Transfer events stays manual review, not paid',function($t){
    $f=solidifiedFixture();$f['inspector']->responses[]=array(
        'status'=>'manual_review','reason'=>'solidified_multiple_transfer_events',
        'block_number'=>null,'block_time'=>null
    );
    $s=$f['service']->run(solidifiedNow());
    $t->eq(1,$s['manual_review']);
    $t->eq(null,lastSolidified($f['db']->pdo)['inspected_payment_id']);
    assertReadOnly($t,$f);
});
$t->run('a falsely positive inspector without validated block metadata is manual review',function($t){
    $f=solidifiedFixture();$f['inspector']->responses[]=array(
        'status'=>'solidified_review_only','reason'=>'fixture_missing_block',
        'block_number'=>null,'block_time'=>null
    );
    $s=$f['service']->run(solidifiedNow());
    $t->eq(1,$s['manual_review']);
    $t->eq('solidified_inspector_block_proof_invalid',lastSolidified($f['db']->pdo)['reason']);
    assertReadOnly($t,$f);
});
$t->run('pending SolidityNode receipt retries with durable exponential backoff',function($t){
    $f=solidifiedFixture();
    $f['inspector']->responses[]=array('status'=>'retryable','reason'=>'solidified_receipt_pending');
    $f['inspector']->responses[]=successSolidified();
    $s=$f['service']->run(solidifiedNow());
    $t->eq(1,$s['retryable']);
    $t->eq(1,lastSolidified($f['db']->pdo)['attempts']);
    $t->eq(0,$f['service']->run(solidifiedNow()->modify('+30 seconds'))['reviewed']);
    $t->eq(1,$f['service']->run(solidifiedNow()->modify('+61 seconds'))['solidified_review_only']);
    assertReadOnly($t,$f);
});
$t->run('receipt transport exception retries without changing orders',function($t){
    $f=solidifiedFixture();$f['inspector']->responses[]=new RuntimeException('transport unavailable');
    $t->eq(1,$f['service']->run(solidifiedNow())['retryable']);
    assertReadOnly($t,$f);
});
$t->run('an order changed during remote finality query invalidates stale proof',function($t){
    $f=solidifiedFixture();$f['inspector']->responses[]=successSolidified();
    $f['inspector']->beforeReturn=function() use($f) {
        $f['db']->pdo->exec("UPDATE payments SET expected_amount_raw='25000000' WHERE payment_id='payment-solid'");
    };
    $s=$f['service']->run(solidifiedNow());
    $t->eq(1,$s['skipped']);
    $t->eq(null,lastSolidified($f['db']->pdo));
    $t->eq(0,(int)$f['db']->pdo->query('SELECT COUNT(*) FROM transactions')->fetchColumn());
});
$t->run('address assignment changed while checking solidity is caught under lock',function($t){
    $f=solidifiedFixture();$f['inspector']->responses[]=successSolidified();
    $f['inspector']->beforeReturn=function() use($f) {
        $f['db']->pdo->exec("UPDATE receiving_addresses SET assigned_payment_id='different' WHERE assigned_payment_id='payment-solid'");
    };
    $s=$f['service']->run(solidifiedNow());
    $t->eq(1,$s['manual_review']);
    $t->eq('locked_receipt_attribution_changed',lastSolidified($f['db']->pdo)['reason']);
    assertReadOnly($t,$f);
});
$t->run('ledger claim inserted while remote verification in flight blocks final-state positive',function($t){
    $f=solidifiedFixture();$f['inspector']->responses[]=successSolidified();
    $f['inspector']->beforeReturn=function() use($f) {
        $f['db']->pdo->prepare(
            "INSERT INTO transactions(chain_code,tx_hash,payment_id,invoice_id,token_code,token_decimals,
             amount_raw,from_address,to_address,block_number,block_time,provider_payload_json,created_at)
             VALUES('TRON',:hash,'other','other_invoice','USDT',6,'12500000',
             '411111111111111111111111111111111111111111',
             '412222222222222222222222222222222222222222',123,'2026-09-20T00:10:00+00:00',
             '{}','2026-09-20T00:11:00+00:00')"
        )->execute(array(':hash'=>str_repeat('a',64)));
    };
    $s=$f['service']->run(solidifiedNow());
    $t->eq(1,$s['manual_review']);
    $t->eq(null,lastSolidified($f['db']->pdo)['inspected_payment_id']);
    $t->eq('waiting_payment',$f['repo']->findById('payment-solid')->status());
});
$t->run('later conflicting observed event revokes previously positive solidified audit',function($t){
    $f=solidifiedFixture();$f['inspector']->responses[]=successSolidified();
    $f['service']->run(solidifiedNow());
    $t->eq('solidified_review_only',lastSolidified($f['db']->pdo)['status']);
    $state=$f['store']->load('scope-solid');
    $identity=array_intersect_key($state,array_flip(array(
        'chain_code','token_code','network_code','receiver_hex','contract_hex','provider_base'
    )));
    $candidate=new IncomingTransferCandidate(
        'TRON','USDT',str_repeat('a',64),
        '413333333333333333333333333333333333333333',
        '412222222222222222222222222222222222222222',
        '41a614f803b6fd780986a42c78ec9c7f77e6ded13c',
        '12500000',strtotime('2026-09-20 00:10:00 UTC')*1000
    );
    $query=new IncomingTransferScan('TRON','USDT','412222222222222222222222222222222222222222',
        strtotime('2026-09-20 00:00:00 UTC')*1000,
        strtotime('2026-09-20 01:00:00 UTC')*1000);
    $f['store']->commitPage('scope-solid',$identity,$state,$query,
        new IncomingTransferPage(array($candidate),null),
        array(array('status'=>'manual_review','reason'=>'fixture_collision','payment_id'=>null)),
        solidifiedNow());
    $t->eq('manual_review',lastSolidified($f['db']->pdo)['status']);
    $t->eq(null,lastSolidified($f['db']->pdo)['inspected_payment_id']);
    assertReadOnly($t,$f);
});
exit($t->finish());
