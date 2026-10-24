<?php
require_once dirname(__DIR__).'/autoload.php';

use CryptoPaymentCore\Chain\ChainVerifier;
use CryptoPaymentCore\Chain\VerificationRequest;
use CryptoPaymentCore\Chain\VerificationResult;
use CryptoPaymentCore\Domain\Invoice\Invoice;
use CryptoPaymentCore\Domain\Payment\Payment;
use CryptoPaymentCore\Domain\Payment\TokenAmount;
use CryptoPaymentRuntime\Asset\ConfiguredAssetRegistry;
use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Database\SqliteDatabase;
use CryptoPaymentRuntime\Discovery\SqliteIncomingTransferCorrelator;
use CryptoPaymentRuntime\Discovery\WatchReceiptReviewService;
use CryptoPaymentRuntime\ReceivingAddress\SqliteReceivingAddressStore;
use CryptoPaymentRuntime\Repository\SqlitePaymentRepository;

if(!extension_loaded('pdo_sqlite')) {
    echo "SKIP  Independent receipt review SQLite acceptance (pdo_sqlite unavailable)\n";
    exit(0);
}

final class ReceiptVerifierStub implements ChainVerifier {
    public array $responses=array();
    public array $requests=array();
    public $beforeReturn=null;
    public function verify(VerificationRequest $request):VerificationResult {
        $this->requests[]=$request;
        if(is_callable($this->beforeReturn))($this->beforeReturn)();
        if(!$this->responses)throw new RuntimeException('Fake verifier response queue exhausted');
        $next=array_shift($this->responses);
        if($next instanceof Throwable)throw $next;
        return $next;
    }
}
final class ReviewTests {
    private int $passed=0,$failed=0;
    public function test(string $name,callable $fn):void {
        try {$fn($this);$this->passed++;echo "PASS  $name\n";}
        catch(Throwable $e){$this->failed++;echo "FAIL  $name: {$e->getMessage()}\n";}
    }
    public function eq($x,$y):void {
        if($x!==$y)throw new RuntimeException('expected '.var_export($x,true).' got '.var_export($y,true));
    }
    public function yes(bool $a):void {$this->eq(true,$a);}
    public function finish():int {echo "{$this->passed} passed, {$this->failed} failed\n";return $this->failed?1:0;}
}
function verifiedReceipt(array $changes=array()):VerificationResult {
    return VerificationResult::fromArray(array_replace(array(
        'ok'=>true,'from_address'=>'411111111111111111111111111111111111111111',
        'to_address'=>'412222222222222222222222222222222222222222',
        'amount_raw'=>'12500000','block_timestamp'=>'2026-09-20 00:10:00',
        'raw_response'=>array('fixture'=>true)
    ),$changes));
}
function reviewNow():DateTimeImmutable {return new DateTimeImmutable('2026-09-20 00:20:00 UTC');}
function reviewFixture():array {
    $config=new RuntimeConfig(':memory:','/tmp/cpc-review-only-lock',str_repeat('a',32),
        false,'https://api.trongrid.io','','TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t','','');
    $db=new SqliteDatabase(':memory:');$db->migrate();
    $assets=new ConfiguredAssetRegistry($config);
    $repo=new SqlitePaymentRepository($db->pdo);
    $addresses=new SqliteReceivingAddressStore($db->pdo,$assets);
    $start=new DateTimeImmutable('2026-09-20 00:00:00 UTC');
    $invoice=new Invoice('invoice-review','TRON',new TokenAmount('USDT','12500000',6),
        '412222222222222222222222222222222222222222','USD','12.50',
        $start,'waiting_payment',null,null,null,null,null,
        $assets->find('TRON','USDT')->fingerprint(),false,
        new DateTimeImmutable('2026-09-20 00:30:00 UTC'));
    $repo->save(new Payment('payment-review','order-review',$invoice));
    $addresses->register('TRON','USDT','mainnet',
        '412222222222222222222222222222222222222222',null,$start);
    $assigned=$addresses->reserve('TRON','USDT','mainnet','payment-review',$start);
    if($assigned===null)throw new RuntimeException('Fixture assignment failed');
    $db->pdo->prepare(
        'INSERT INTO watch_scan_state(scope_id,chain_code,token_code,network_code,receiver_hex,
         contract_hex,provider_base,window_start_ms,window_end_ms,next_cursor,completed_until_ms,updated_at)
         VALUES(:s,:c,:a,:n,:receiver,:contract,:api,:first,:last,NULL,:done,:updated)'
    )->execute(array(
        ':s'=>'scope-review',':c'=>'TRON',':a'=>'USDT',':n'=>'mainnet',
        ':receiver'=>'412222222222222222222222222222222222222222',
        ':contract'=>'41a614f803b6fd780986a42c78ec9c7f77e6ded13c',
        ':api'=>'https://api.trongrid.io',':first'=>strtotime('2026-09-20 00:00:00 UTC')*1000,
        ':last'=>strtotime('2026-09-20 01:00:00 UTC')*1000,
        ':done'=>strtotime('2026-09-20 01:00:00 UTC')*1000,':updated'=>$start->format(DATE_ATOM)
    ));
    reviewObservation($db->pdo);
    $stub=new ReceiptVerifierStub();
    $service=new WatchReceiptReviewService(
        $db->pdo,new SqliteIncomingTransferCorrelator($db->pdo,$assets),$stub
    );
    return compact('db','repo','addresses','stub','service','assets','start');
}
function reviewObservation(PDO $pdo,string $eventId='obs-a',string $hashCharacter='a',
                            string $from='411111111111111111111111111111111111111111'):void {
    $q=$pdo->prepare(
        'INSERT INTO watch_observations(event_id,scope_id,chain_code,token_code,transaction_hash,
         sender_hex,receiver_hex,contract_hex,amount_raw,block_timestamp_ms,
         correlation_status,correlation_reason,matched_payment_id,first_seen_at)
         VALUES(:id,:scope,:chain,:asset,:hash,:sender,:receiver,:contract,:amount,:ms,
                :status,:reason,:payment,:seen)'
    );
    $q->execute(array(
        ':id'=>$eventId,':scope'=>'scope-review',':chain'=>'TRON',':asset'=>'USDT',
        ':hash'=>str_repeat($hashCharacter,64),':sender'=>$from,
        ':receiver'=>'412222222222222222222222222222222222222222',
        ':contract'=>'41a614f803b6fd780986a42c78ec9c7f77e6ded13c',
        ':amount'=>'12500000',':ms'=>strtotime('2026-09-20 00:10:00 UTC')*1000,
        ':status'=>'matched_pending_verification',':reason'=>'unique_exclusive_wallet',
        ':payment'=>'payment-review',':seen'=>'2026-09-20T00:15:00+00:00'
    ));
}
function lastReview(PDO $db):?array {
    $r=$db->query("SELECT * FROM watch_receipt_reviews WHERE event_id='obs-a'")->fetch(PDO::FETCH_ASSOC);
    return is_array($r)?$r:null;
}
function assertNoSettlement(ReviewTests $t,array $f):void {
    $t->eq('waiting_payment',$f['repo']->findById('payment-review')->status());
    $t->eq(0,(int)$f['db']->pdo->query('SELECT COUNT(*) FROM transactions')->fetchColumn());
    $t->eq(0,(int)$f['db']->pdo->query('SELECT COUNT(*) FROM outbox_events')->fetchColumn());
}
$t=new ReviewTests();
$t->test('independent confirmed receipt stores review-only result and leaves payment ledger untouched',function($t) {
    $f=reviewFixture();$f['stub']->responses[]=verifiedReceipt();
    $stats=$f['service']->run(reviewNow(),1);
    $t->eq(1,$stats['verified_review_only']);
    $t->eq('verified_review_only',lastReview($f['db']->pdo)['status']);
    $t->eq('payment-review',lastReview($f['db']->pdo)['inspected_payment_id']);
    $t->eq(str_repeat('a',64),$f['stub']->requests[0]->transactionHash);
    $t->eq('12500000',$f['stub']->requests[0]->expectedAmountRaw);
    assertNoSettlement($t,$f);
});
$t->test('re-running a review does not requery successfully reviewed event',function($t) {
    $f=reviewFixture();$f['stub']->responses[]=verifiedReceipt();
    $f['service']->run(reviewNow());
    $stats=$f['service']->run(reviewNow()->modify('+1 hour'));
    $t->eq(0,$stats['reviewed']);$t->eq(1,count($f['stub']->requests));
});
foreach(array(
    'history amount differs from receipt'=>array('amount_raw'=>'13000000'),
    'history sender differs from receipt'=>array('from_address'=>'413333333333333333333333333333333333333333'),
    'history receiver differs from receipt'=>array('to_address'=>'413333333333333333333333333333333333333333'),
    'history timestamp differs from receipt'=>array('block_timestamp'=>'2026-09-20 00:10:01'),
    'history receipt omits timestamp'=>array('block_timestamp'=>null)
) as $name=>$overrides) {
    $t->test($name.' is manual review, never verified',function($t) use($overrides) {
        $f=reviewFixture();$f['stub']->responses[]=verifiedReceipt($overrides);
        $stats=$f['service']->run(reviewNow());
        $t->eq(1,$stats['manual_review']);
        $t->eq('history_vs_receipt_mismatch',lastReview($f['db']->pdo)['reason']);
        assertNoSettlement($t,$f);
    });
}
$t->test('chain verifier rejecting receipt remains merchant review',function($t) {
    $f=reviewFixture();$f['stub']->responses[]=VerificationResult::fromArray(
        array('ok'=>false,'code'=>'wrong_token')
    );
    $stats=$f['service']->run(reviewNow());
    $t->eq(1,$stats['manual_review']);
    $t->eq(null,lastReview($f['db']->pdo)['inspected_payment_id']);
    assertNoSettlement($t,$f);
});
$t->test('temporary provider outage schedules backoff and rechecks later',function($t) {
    $f=reviewFixture();
    $f['stub']->responses[]=VerificationResult::fromArray(array('ok'=>false,'code'=>'tron_api_error'));
    $f['stub']->responses[]=verifiedReceipt();
    $first=$f['service']->run(reviewNow());
    $t->eq(1,$first['retryable']);$t->eq(1,lastReview($f['db']->pdo)['attempts']);
    $t->eq(0,$f['service']->run(reviewNow()->modify('+30 seconds'))['reviewed']);
    $second=$f['service']->run(reviewNow()->modify('+61 seconds'));
    $t->eq(1,$second['verified_review_only']);
    $t->eq(2,lastReview($f['db']->pdo)['attempts']);
    assertNoSettlement($t,$f);
});
$t->test('exception in upstream verifier is captured as retryable not paid',function($t) {
    $f=reviewFixture();$f['stub']->responses[]=new RuntimeException('simulated provider timeout');
    $stats=$f['service']->run(reviewNow());
    $t->eq(1,$stats['retryable']);assertNoSettlement($t,$f);
});
$t->test('changed payment amount during provider request makes stale proof non-authoritative',function($t) {
    $f=reviewFixture();$f['stub']->responses[]=verifiedReceipt();
    $f['stub']->beforeReturn=function() use($f) {
        $f['db']->pdo->exec("UPDATE payments SET expected_amount_raw='13500000' WHERE payment_id='payment-review'");
    };
    $stats=$f['service']->run(reviewNow());
    $t->eq(1,$stats['skipped']);$t->eq(null,lastReview($f['db']->pdo));
    $t->eq(0,(int)$f['db']->pdo->query('SELECT COUNT(*) FROM transactions')->fetchColumn());
});
$t->test('changed ownership during provider request fails locked recheck',function($t) {
    $f=reviewFixture();$f['stub']->responses[]=verifiedReceipt();
    $f['stub']->beforeReturn=function() use($f) {
        $f['db']->pdo->exec("UPDATE receiving_addresses SET assigned_payment_id='other' WHERE assigned_payment_id='payment-review'");
    };
    $stats=$f['service']->run(reviewNow());
    $t->eq(1,$stats['manual_review']);
    $t->eq('locked_invoice_correlation_changed',lastReview($f['db']->pdo)['reason']);
    assertNoSettlement($t,$f);
});
$t->test('replayed already-claimed transaction is declined under lock',function($t) {
    $f=reviewFixture();$f['stub']->responses[]=verifiedReceipt();
    $f['stub']->beforeReturn=function() use($f) {
        $q=$f['db']->pdo->prepare(
            'INSERT INTO transactions(chain_code,tx_hash,payment_id,invoice_id,token_code,token_decimals,
             amount_raw,from_address,to_address,block_number,block_time,provider_payload_json,created_at)
             VALUES(:c,:h,:p,:i,:t,:d,:a,:from,:to,:bn,:bt,:payload,:created)'
        );
        $q->execute(array(
            ':c'=>'TRON',':h'=>str_repeat('a',64),':p'=>'other_payment',':i'=>'other_invoice',
            ':t'=>'USDT',':d'=>6,':a'=>'12500000',
            ':from'=>'411111111111111111111111111111111111111111',
            ':to'=>'412222222222222222222222222222222222222222',
            ':bn'=>4,':bt'=>'2026-09-20T00:10:00+00:00',
            ':payload'=>'{}',':created'=>'2026-09-20T00:11:00+00:00'
        ));
    };
    $stats=$f['service']->run(reviewNow());
    $t->eq(1,$stats['manual_review']);
    $t->eq('locked_invoice_correlation_changed',lastReview($f['db']->pdo)['reason']);
    $t->eq(1,(int)$f['db']->pdo->query('SELECT COUNT(*) FROM transactions')->fetchColumn());
    $t->eq('waiting_payment',$f['repo']->findById('payment-review')->status());
});
$t->test('distinct token transfers in same transaction never receive verified review-only',function($t) {
    $f=reviewFixture();reviewObservation($f['db']->pdo,'obs-b','a',
        '413333333333333333333333333333333333333333');
    $f['stub']->responses[]=verifiedReceipt();
    $stats=$f['service']->run(reviewNow(),1);
    $t->eq(1,$stats['manual_review']);
    $t->eq('transaction_contains_multiple_observations',lastReview($f['db']->pdo)['reason']);
    assertNoSettlement($t,$f);
});
$t->test('later different event under same hash downgrades already verified review',function($t) {
    $f=reviewFixture();$f['stub']->responses[]=verifiedReceipt();
    $f['service']->run(reviewNow());
    $t->eq('verified_review_only',lastReview($f['db']->pdo)['status']);

    $watchStore=new \CryptoPaymentRuntime\Discovery\SqliteWatchStore($f['db']->pdo);
    $old=$watchStore->load('scope-review');
    $identity=array_intersect_key($old,array_flip(array(
        'chain_code','token_code','network_code','receiver_hex','contract_hex','provider_base'
    )));
    $query=new \CryptoPaymentCore\Chain\IncomingTransferScan(
        'TRON','USDT','412222222222222222222222222222222222222222',
        strtotime('2026-09-20 00:00:00 UTC')*1000,
        strtotime('2026-09-20 01:00:00 UTC')*1000,100
    );
    $event=new \CryptoPaymentCore\Chain\IncomingTransferCandidate(
        'TRON','USDT',str_repeat('a',64),'413333333333333333333333333333333333333333',
        '412222222222222222222222222222222222222222',
        '41a614f803b6fd780986a42c78ec9c7f77e6ded13c',
        '12500000',strtotime('2026-09-20 00:10:00 UTC')*1000
    );
    $page=new \CryptoPaymentCore\Chain\IncomingTransferPage(array($event),null);
    $watchStore->commitPage('scope-review',$identity,$old,$query,$page,array(
        array('status'=>'matched_pending_verification','reason'=>'unique_exclusive_wallet',
              'payment_id'=>'payment-review')
    ),reviewNow());
    $t->eq('manual_review',lastReview($f['db']->pdo)['status']);
    $t->eq(null,lastReview($f['db']->pdo)['inspected_payment_id']);
    $t->eq('transaction_contains_multiple_observations',lastReview($f['db']->pdo)['reason']);
    $t->eq(0,(int)$f['db']->pdo->query('SELECT COUNT(*) FROM transactions')->fetchColumn());
});
$t->test('preexisting manual-review observation is ignored',function($t) {
    $f=reviewFixture();
    $f['db']->pdo->exec("UPDATE watch_observations SET correlation_status='manual_review', matched_payment_id=NULL WHERE event_id='obs-a'");
    $stats=$f['service']->run(reviewNow());
    $t->eq(0,$stats['reviewed']);$t->eq(0,count($f['stub']->requests));
});
exit($t->finish());
