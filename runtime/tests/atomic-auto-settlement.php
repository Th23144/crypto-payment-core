<?php
require_once dirname(__DIR__).'/autoload.php';

use CryptoPaymentCore\Application\AtomicAutomaticSettlementService;
use CryptoPaymentCore\Application\AutomaticSettlementPreflight;
use CryptoPaymentCore\Chain\IncomingTransferCandidate;
use CryptoPaymentCore\Contracts\AtomicSettlementOutbox;
use CryptoPaymentCore\Contracts\SolidifiedReceiptInspector;
use CryptoPaymentCore\Domain\Event\DomainEvent;
use CryptoPaymentCore\Domain\Invoice\Invoice;
use CryptoPaymentCore\Domain\Payment\Payment;
use CryptoPaymentCore\Domain\Payment\TokenAmount;
use CryptoPaymentRuntime\Asset\ConfiguredAssetRegistry;
use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Database\SqliteDatabase;
use CryptoPaymentRuntime\Discovery\SqliteAutomaticSettlementEvidenceStore;
use CryptoPaymentRuntime\Discovery\SqliteIncomingTransferCorrelator;
use CryptoPaymentRuntime\Event\SqliteOutboxPublisher;
use CryptoPaymentRuntime\Lock\SqliteImmediateSettlementLockManager;
use CryptoPaymentRuntime\ReceivingAddress\SqliteReceivingAddressStore;
use CryptoPaymentRuntime\Repository\SqlitePaymentRepository;
use CryptoPaymentRuntime\Repository\SqliteTransactionRepository;
use CryptoPaymentRuntime\Support\SystemClock;

if(!extension_loaded('pdo_sqlite')){
    echo "SKIP  Experimental atomic settlement SQLite fixture (pdo_sqlite unavailable)\n";
    exit(0);
}

final class AtomicReceiptStub implements SolidifiedReceiptInspector {
    public array $answers=array(),$calls=array();
    public $onFetch=null;
    public function __construct(private readonly PDO $pdo){}
    public function inspect(IncomingTransferCandidate $candidate):array {
        if($this->pdo->inTransaction())throw new RuntimeException('Provider request under a DB transaction.');
        $this->calls[]=$candidate;
        if(is_callable($this->onFetch))($this->onFetch)();
        if(!$this->answers)throw new RuntimeException('Fixture proof queue empty');
        $answer=array_shift($this->answers);
        if($answer instanceof Throwable)throw $answer;
        return $answer;
    }
}
final class AtomicOutboxFail implements AtomicSettlementOutbox {
    public function __construct(private readonly SqliteOutboxPublisher $real){}
    public function publish(DomainEvent $event):void {
        $this->real->publish($event);
        throw new RuntimeException('Injected failure AFTER inserting event into transactional outbox.');
    }
}
final class AtomicTests {
    private int $ok=0,$bad=0;
    public function test(string $name,callable $fn):void {
        try{$fn($this);$this->ok++;echo "PASS  $name\n";}
        catch(Throwable $e){$this->bad++;echo "FAIL  $name: {$e->getMessage()}\n";}
    }
    public function eq($expected,$actual):void {
        if($expected!==$actual)throw new RuntimeException('expected '.var_export($expected,true).' got '.var_export($actual,true));
    }
    public function fails(callable $fn):void {
        try{$fn();}catch(Throwable $e){return;}
        throw new RuntimeException('Expected atomic rollback exception.');
    }
    public function done():int {echo "{$this->ok} passed, {$this->bad} failed\n";return $this->bad?1:0;}
}
function atomicProof():array {
    return array(
        'status'=>'solidified_review_only',
        'reason'=>'exactly_one_transfer_in_solidified_receipt',
        'block_number'=>1234567,
        'block_time'=>'2026-09-20 00:10:00'
    );
}
function atomicFixture(bool $enabled=true,bool $failOutbox=false):array {
    $config=new RuntimeConfig(':memory:','/tmp/cpc-atomic-test',str_repeat('a',32),
        false,'https://api.trongrid.io','',
        'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t','','');
    $db=new SqliteDatabase(':memory:');$db->migrate();
    $assets=new ConfiguredAssetRegistry($config);
    $payments=new SqlitePaymentRepository($db->pdo);
    $transactions=new SqliteTransactionRepository($db->pdo);
    $receiver='412222222222222222222222222222222222222222';
    $invoice=new Invoice('invoice-atomic','TRON',new TokenAmount('USDT','12500000',6),
        $receiver,'USD','12.50',new DateTimeImmutable('2026-09-20 00:00:00 UTC'),
        'expired',null,null,null,null,null,
        $assets->find('TRON','USDT')->fingerprint(),false,
        new DateTimeImmutable('2026-09-20 00:30:00 UTC'));
    $payments->save(new Payment('payment-atomic','order-atomic',$invoice));
    $assigned=new SqliteReceivingAddressStore($db->pdo,$assets);
    $start=new DateTimeImmutable('2026-09-20 00:00:00 UTC');
    $assigned->register('TRON','USDT','mainnet',$receiver,null,$start);
    if($assigned->reserve('TRON','USDT','mainnet','payment-atomic',$start)===null)
        throw new RuntimeException('Fixture receiver allocation failed');
    $hash=str_repeat('a',64);
    $db->pdo->prepare(
        "INSERT INTO watch_scan_state(scope_id,chain_code,token_code,network_code,
         receiver_hex,contract_hex,provider_base,window_start_ms,window_end_ms,
         next_cursor,completed_until_ms,updated_at)
         VALUES('scope-atomic','TRON','USDT','mainnet',:receiver,
         '41a614f803b6fd780986a42c78ec9c7f77e6ded13c','https://api.trongrid.io',
         :from,:to,NULL,:done,'2026-09-20T00:20:00+00:00')"
    )->execute(array(
        ':receiver'=>$receiver,':from'=>strtotime('2026-09-20 00:00:00 UTC')*1000,
        ':to'=>strtotime('2026-09-20 01:00:00 UTC')*1000,
        ':done'=>strtotime('2026-09-20 01:00:00 UTC')*1000
    ));
    $db->pdo->prepare(
        "INSERT INTO watch_observations(event_id,scope_id,chain_code,token_code,transaction_hash,
         sender_hex,receiver_hex,contract_hex,amount_raw,block_timestamp_ms,correlation_status,
         correlation_reason,matched_payment_id,first_seen_at)
         VALUES('obs-atomic','scope-atomic','TRON','USDT',:hash,
         '411111111111111111111111111111111111111111',:receiver,
         '41a614f803b6fd780986a42c78ec9c7f77e6ded13c',
         '12500000',:ms,'matched_pending_verification',
         'exclusive_assigned_receiver','payment-atomic','2026-09-20T00:12:00+00:00')"
    )->execute(array(
        ':hash'=>$hash,':receiver'=>$receiver,
        ':ms'=>strtotime('2026-09-20 00:10:00 UTC')*1000
    ));
    $db->pdo->exec(
        "INSERT INTO watch_receipt_reviews(event_id,status,reason,inspected_payment_id,
         checked_at,attempts,next_attempt_at,verified_block_time)
         VALUES('obs-atomic','verified_review_only','fixture','payment-atomic',
         '2026-09-20T00:13:00+00:00',1,NULL,'2026-09-20T00:10:00+00:00')"
    );
    $db->pdo->exec(
        "INSERT INTO watch_solidified_reviews(event_id,status,reason,inspected_payment_id,
         checked_at,attempts,next_attempt_at,solidified_block_number,solidified_block_time)
         VALUES('obs-atomic','solidified_review_only','fixture','payment-atomic',
         '2026-09-20T00:15:00+00:00',1,NULL,1234567,'2026-09-20 00:10:00')"
    );
    $lockDir=sys_get_temp_dir().'/cpc-atomic-gates-'.bin2hex(random_bytes(7));
    $locks=new SqliteImmediateSettlementLockManager($lockDir,$db->pdo);
    $evidence=new SqliteAutomaticSettlementEvidenceStore($db->pdo);
    $correlator=new SqliteIncomingTransferCorrelator($db->pdo,$assets);
    $preflight=new AutomaticSettlementPreflight($payments,$transactions,$locks,$assets,$evidence,$correlator);
    $inspector=new AtomicReceiptStub($db->pdo);
    $realEvents=new SqliteOutboxPublisher($db->pdo);
    $events=$failOutbox?new AtomicOutboxFail($realEvents):$realEvents;
    $settlement=new AtomicAutomaticSettlementService(
        $preflight,$evidence,$inspector,$payments,$transactions,$locks,
        new SystemClock(),$events,$enabled
    );
    return compact('db','assets','payments','transactions','inspector','settlement','hash','locks','evidence');
}
function atomicRun(array $fixture):array {
    return $fixture['settlement']->settle('obs-atomic','payment-atomic',$fixture['hash']);
}
function ledgerCounts(array $f):array {
    return array(
        'tx'=>(int)$f['db']->pdo->query('SELECT COUNT(*) FROM transactions')->fetchColumn(),
        'outbox'=>(int)$f['db']->pdo->query('SELECT COUNT(*) FROM outbox_events')->fetchColumn(),
        'payment'=>$f['payments']->findById('payment-atomic')->status()
    );
}

$t=new AtomicTests();
$t->test('SQLite payment lock is PDO-tracked and releases its writer reservation after commit',function($t) {
    $f=atomicFixture();
    $status=$f['locks']->synchronized('payment:payment-atomic',function()use($f):bool {
        $touched=(int)$f['db']->pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn();
        if($touched!==1)throw new RuntimeException('Fixture payment missing under transaction.');
        return $f['db']->pdo->inTransaction();
    });
    $t->eq(true,$status);
    $t->eq(false,$f['db']->pdo->inTransaction());
    $t->eq(array('tx'=>0,'outbox'=>0,'payment'=>'expired'),ledgerCounts($f));
});
$t->test('feature flag is OFF by default; nothing may be inspected or claimed',function($t) {
    $f=atomicFixture(false);$r=atomicRun($f);
    $t->eq('not_settled',$r['status']);
    $t->eq('atomic_settlement_disabled',$r['reason']);
    $t->eq(0,count($f['inspector']->calls));
    $t->eq(array('tx'=>0,'outbox'=>0,'payment'=>'expired'),ledgerCounts($f));
});
$t->test('on-time solidified transfer is settled atomically after invoice locally expired',function($t) {
    $f=atomicFixture();$f['inspector']->answers[]=atomicProof();
    $r=atomicRun($f);
    $t->eq('settled',$r['status']);
    $t->eq('payment_confirmed',$r['reason']);
    $t->eq(array('tx'=>1,'outbox'=>1,'payment'=>'paid_confirmed'),ledgerCounts($f));
    $t->eq('payment-atomic',$f['transactions']->findByChainAndHash('TRON',$f['hash'])->paymentId());
    $row=$f['db']->pdo->query('SELECT event_name,payload_json FROM outbox_events')->fetch(PDO::FETCH_ASSOC);
    $t->eq('payment.confirmed',$row['event_name']);
    $t->eq('payment-atomic',json_decode($row['payload_json'],true)['payment_id']);
    $t->eq(1,count($f['inspector']->calls));
    $t->eq('12500000',$f['payments']->findById('payment-atomic')->invoice()->paidAmount()->raw());
});
$t->test('same event+hash replay never generates second payment or outbox event',function($t) {
    $f=atomicFixture();$f['inspector']->answers[]=atomicProof();
    $t->eq('settled',atomicRun($f)['status']);
    $t->eq('not_settled',atomicRun($f)['status']);
    $t->eq(array('tx'=>1,'outbox'=>1,'payment'=>'paid_confirmed'),ledgerCounts($f));
    $t->eq(1,count($f['inspector']->calls));
});
$t->test('upstream solidified receipt is missing: no mutation or event',function($t) {
    $f=atomicFixture();$f['inspector']->answers[]=array(
        'status'=>'retryable','reason'=>'solidified_body_pending'
    );
    $t->eq('not_settled',atomicRun($f)['status']);
    $t->eq(array('tx'=>0,'outbox'=>0,'payment'=>'expired'),ledgerCounts($f));
});
$t->test('fresh inspector throwing cannot write a transaction',function($t) {
    $f=atomicFixture();$f['inspector']->answers[]=new RuntimeException('synthetic provider timeout');
    $t->eq('not_settled',atomicRun($f)['status']);
    $t->eq(array('tx'=>0,'outbox'=>0,'payment'=>'expired'),ledgerCounts($f));
});
$t->test('fake success with mismatched solidified block height cannot settle',function($t) {
    $f=atomicFixture();$f['inspector']->answers[]=array_replace(atomicProof(),array('block_number'=>1234568));
    $t->eq('not_settled',atomicRun($f)['status']);
    $t->eq(array('tx'=>0,'outbox'=>0,'payment'=>'expired'),ledgerCounts($f));
});
$t->test('fake success with block timestamp drift is rejected',function($t) {
    $f=atomicFixture();$f['inspector']->answers[]=array_replace(atomicProof(),array('block_time'=>'2026-09-20 00:10:01'));
    $t->eq('not_settled',atomicRun($f)['status']);
    $t->eq(array('tx'=>0,'outbox'=>0,'payment'=>'expired'),ledgerCounts($f));
});
foreach(array(
    'invoice cancelled during remote request'=>"UPDATE payments SET status='cancelled' WHERE payment_id='payment-atomic'",
    'invoice amount changed during remote request'=>"UPDATE payments SET expected_amount_raw='15000000' WHERE payment_id='payment-atomic'",
    'receiver assigned elsewhere during remote request'=>"UPDATE receiving_addresses SET assigned_payment_id='someone_else' WHERE assigned_payment_id='payment-atomic'",
    'initial receipt review revoked'=>"UPDATE watch_receipt_reviews SET status='manual_review' WHERE event_id='obs-atomic'",
    'solidified review revoked'=>"UPDATE watch_solidified_reviews SET status='manual_review' WHERE event_id='obs-atomic'",
    'wallet scope provider changed'=>"UPDATE watch_scan_state SET provider_base='https://fake.invalid' WHERE scope_id='scope-atomic'",
    'transaction block time changed'=>"UPDATE watch_observations SET block_timestamp_ms=1790008200000 WHERE event_id='obs-atomic'",
    'token contract changed'=>"UPDATE watch_observations SET contract_hex='413333333333333333333333333333333333333333' WHERE event_id='obs-atomic'",
) as $label=>$mutation) {
    $t->test($label.' never allows stale proof to settle',function($t)use($mutation) {
        $f=atomicFixture();$f['inspector']->answers[]=atomicProof();
        $f['inspector']->onFetch=function()use($f,$mutation){
            $f['db']->pdo->exec($mutation);
        };
        $r=atomicRun($f);
        $t->eq('not_settled',$r['status']);
        $t->eq(0,(int)$f['db']->pdo->query('SELECT COUNT(*) FROM transactions')->fetchColumn());
        $t->eq(0,(int)$f['db']->pdo->query('SELECT COUNT(*) FROM outbox_events')->fetchColumn());
    });
}
$t->test('second direct-use order sharing wallet makes final preflight reject',function($t) {
    $f=atomicFixture();$f['inspector']->answers[]=atomicProof();
    $f['inspector']->onFetch=function()use($f) {
        $original=$f['payments']->findById('payment-atomic')->invoice();
        $new=new Invoice('invoice-conflicting','TRON',new TokenAmount('USDT','12500000',6),
            $original->receiverAddress(),'USD','12.50',$original->createdAt(),'waiting_payment');
        $f['payments']->save(new Payment('payment-other','order-other',$new));
    };
    $t->eq('not_settled',atomicRun($f)['status']);
    $t->eq(array('tx'=>0,'outbox'=>0,'payment'=>'expired'),ledgerCounts($f));
});
$t->test('transaction claimed by another order while provider checks is never re-claimed',function($t) {
    $f=atomicFixture();$f['inspector']->answers[]=atomicProof();
    $f['inspector']->onFetch=function()use($f) {
        $f['db']->pdo->prepare(
            "INSERT INTO transactions(chain_code,tx_hash,payment_id,invoice_id,token_code,token_decimals,
             amount_raw,from_address,to_address,block_number,block_time,provider_payload_json,created_at)
             VALUES('TRON',:hash,'another','another_invoice','USDT',6,'12500000',
             '411111111111111111111111111111111111111111',
             '412222222222222222222222222222222222222222',1,'2026-09-20T00:10:00+00:00',
             '{}','2026-09-20T00:20:00+00:00')"
        )->execute(array(':hash'=>$f['hash']));
    };
    $t->eq('not_settled',atomicRun($f)['status']);
    $t->eq(1,(int)$f['db']->pdo->query('SELECT COUNT(*) FROM transactions')->fetchColumn());
    $t->eq('expired',$f['payments']->findById('payment-atomic')->status());
});
$t->test('AFTER outbox write injected failure rolls back tx claim, payment AND event',function($t) {
    $f=atomicFixture(true,true);$f['inspector']->answers[]=atomicProof();
    $t->fails(fn()=>atomicRun($f));
    $t->eq(array('tx'=>0,'outbox'=>0,'payment'=>'expired'),ledgerCounts($f));
});
$t->test('late chain timestamp cannot settle despite audit status declaring approval',function($t) {
    $f=atomicFixture();
    $f['db']->pdo->exec("UPDATE watch_observations SET block_timestamp_ms=1790008200000 WHERE event_id='obs-atomic'");
    $t->eq('not_settled',atomicRun($f)['status']);
    $t->eq(0,count($f['inspector']->calls));
    $t->eq(array('tx'=>0,'outbox'=>0,'payment'=>'expired'),ledgerCounts($f));
});
exit($t->done());
