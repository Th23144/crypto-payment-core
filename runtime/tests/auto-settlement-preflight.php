<?php
require_once dirname(__DIR__).'/autoload.php';

use CryptoPaymentCore\Application\AutomaticSettlementPreflight;
use CryptoPaymentCore\Domain\Invoice\Invoice;
use CryptoPaymentCore\Domain\Payment\Payment;
use CryptoPaymentCore\Domain\Payment\TokenAmount;
use CryptoPaymentRuntime\Asset\ConfiguredAssetRegistry;
use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Database\SqliteDatabase;
use CryptoPaymentRuntime\Discovery\SqliteAutomaticSettlementEvidenceStore;
use CryptoPaymentRuntime\Discovery\SqliteIncomingTransferCorrelator;
use CryptoPaymentRuntime\Lock\SqliteTransactionalLockManager;
use CryptoPaymentRuntime\ReceivingAddress\SqliteReceivingAddressStore;
use CryptoPaymentRuntime\Repository\SqlitePaymentRepository;
use CryptoPaymentRuntime\Repository\SqliteTransactionRepository;

if(!extension_loaded('pdo_sqlite')) {
    echo "SKIP  Automatic settlement preflight SQLite suite: pdo_sqlite unavailable\n";
    exit(0);
}

final class PreflightSuite {
    private int $passes=0,$failures=0;
    public function run(string $name,callable $fn):void {
        try{$fn($this);$this->passes++;echo "PASS  $name\n";}
        catch(Throwable $e){$this->failures++;echo "FAIL  $name: ".$e->getMessage()."\n";}
    }
    public function eq($a,$b):void {
        if($a!==$b)throw new RuntimeException('expected '.var_export($a,true).' got '.var_export($b,true));
    }
    public function done():int {echo "{$this->passes} passed, {$this->failures} failed\n";return $this->failures?1:0;}
}
function preflightFixture():array {
    $config=new RuntimeConfig(':memory:','/tmp/cpc-preflight-fixture',
        str_repeat('a',32),false,'https://api.trongrid.io','',
        'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t','','');
    $db=new SqliteDatabase(':memory:');$db->migrate();
    $assets=new ConfiguredAssetRegistry($config);
    $payments=new SqlitePaymentRepository($db->pdo);
    $transactions=new SqliteTransactionRepository($db->pdo);
    $addresses=new SqliteReceivingAddressStore($db->pdo,$assets);
    $lockDir=sys_get_temp_dir().'/cpc-preflight-locks-'.bin2hex(random_bytes(5));
    $locks=new SqliteTransactionalLockManager($lockDir,$db->pdo);
    $evidence=new SqliteAutomaticSettlementEvidenceStore($db->pdo);
    $correlator=new SqliteIncomingTransferCorrelator($db->pdo,$assets);
    $preflight=new AutomaticSettlementPreflight($payments,$transactions,$locks,$assets,$evidence,$correlator);
    $receiver='412222222222222222222222222222222222222222';
    $now=new DateTimeImmutable('2026-09-20 00:00:00 UTC');
    $invoice=new Invoice('invoice-preflight','TRON',new TokenAmount('USDT','12500000',6),
        $receiver,'USD','12.50',$now,'expired',
        null,null,null,null,null,
        $assets->find('TRON','USDT')->fingerprint(),false,
        new DateTimeImmutable('2026-09-20 00:30:00 UTC'));
    $payments->save(new Payment('payment-preflight','order-preflight',$invoice));
    $addresses->register('TRON','USDT','mainnet',$receiver,null,$now);
    if($addresses->reserve('TRON','USDT','mainnet','payment-preflight',$now)===null) {
        throw new RuntimeException('Failed to allocate fixture address');
    }
    $hash=str_repeat('a',64);
    $db->pdo->prepare(
        'INSERT INTO watch_scan_state(scope_id,chain_code,token_code,network_code,
         receiver_hex,contract_hex,provider_base,window_start_ms,window_end_ms,
         next_cursor,completed_until_ms,updated_at)
         VALUES(:id,:c,:a,:n,:r,:contract,:provider,:start,:end,NULL,:end2,:updated)'
    )->execute(array(
        ':id'=>'scope-preflight',':c'=>'TRON',':a'=>'USDT',':n'=>'mainnet',
        ':r'=>$receiver,':contract'=>'41a614f803b6fd780986a42c78ec9c7f77e6ded13c',
        ':provider'=>'https://api.trongrid.io',
        ':start'=>strtotime('2026-09-20 00:00:00 UTC')*1000,
        ':end'=>strtotime('2026-09-20 01:00:00 UTC')*1000,
        ':end2'=>strtotime('2026-09-20 01:00:00 UTC')*1000,
        ':updated'=>'2026-09-20T00:20:00+00:00'
    ));
    $db->pdo->prepare(
        "INSERT INTO watch_observations(event_id,scope_id,chain_code,token_code,transaction_hash,
         sender_hex,receiver_hex,contract_hex,amount_raw,block_timestamp_ms,correlation_status,
         correlation_reason,matched_payment_id,first_seen_at)
         VALUES('obs-preflight','scope-preflight','TRON','USDT',:hash,
         '411111111111111111111111111111111111111111',
         '412222222222222222222222222222222222222222',
         '41a614f803b6fd780986a42c78ec9c7f77e6ded13c',
         '12500000',:ms,'matched_pending_verification',
         'exclusive_assigned_receiver','payment-preflight','2026-09-20T00:12:00+00:00')"
    )->execute(array(':hash'=>$hash,':ms'=>strtotime('2026-09-20 00:10:00 UTC')*1000));
    $db->pdo->exec(
        "INSERT INTO watch_receipt_reviews(event_id,status,reason,inspected_payment_id,
         checked_at,attempts,next_attempt_at,verified_block_time)
         VALUES('obs-preflight','verified_review_only','fixture','payment-preflight',
         '2026-09-20T00:13:00+00:00',1,NULL,'2026-09-20T00:10:00+00:00')"
    );
    $db->pdo->exec(
        "INSERT INTO watch_solidified_reviews(event_id,status,reason,inspected_payment_id,
         checked_at,attempts,next_attempt_at,solidified_block_number,solidified_block_time)
         VALUES('obs-preflight','solidified_review_only','fixture','payment-preflight',
         '2026-09-20T00:15:00+00:00',1,NULL,1234567,'2026-09-20 00:10:00')"
    );
    return compact('db','assets','payments','transactions','addresses','preflight','evidence','hash');
}
function assessFixture(array $f):array {
    return $f['preflight']->assess('obs-preflight','payment-preflight',$f['hash']);
}
function updateFixture(array $f,string $sql):void {$f['db']->pdo->exec($sql);}
function noSettlement(PreflightSuite $t,array $f):void {
    $t->eq('expired',$f['payments']->findById('payment-preflight')->status());
    $t->eq(0,(int)$f['db']->pdo->query('SELECT COUNT(*) FROM transactions')->fetchColumn());
    $t->eq(0,(int)$f['db']->pdo->query('SELECT COUNT(*) FROM outbox_events')->fetchColumn());
}
$t=new PreflightSuite();
$t->run('on-time chain payment still passes non-authorizing preflight after local invoice expired',function($t) {
    $f=preflightFixture();
    $r=assessFixture($f);
    $t->eq('preflight_passed_not_authorized',$r['status']);
    $t->eq('payment-preflight',$r['payment_id']);
    noSettlement($t,$f);
});
$t->run('independent SQLite evidence cannot be consulted without Core settlement lock transaction',function($t) {
    $f=preflightFixture();$threw=false;
    try{$f['evidence']->findByEventId('obs-preflight');}catch(RuntimeException $e){$threw=true;}
    $t->eq(true,$threw);noSettlement($t,$f);
});
$t->run('expired chain transfer is not auto accepted even when stored review rows are positive',function($t) {
    $f=preflightFixture();
    updateFixture($f,"UPDATE watch_observations SET block_timestamp_ms=1790008200000 WHERE event_id='obs-preflight'");
    $t->eq('manual_review',assessFixture($f)['status']);
    noSettlement($t,$f);
});
foreach(array(
    'initial provider audit no longer verified'=>"UPDATE watch_receipt_reviews SET status='retryable' WHERE event_id='obs-preflight'",
    'solidified audit changed to manual'=>"UPDATE watch_solidified_reviews SET status='manual_review' WHERE event_id='obs-preflight'",
    'review payment id does not match'=>"UPDATE watch_solidified_reviews SET inspected_payment_id='other' WHERE event_id='obs-preflight'",
    'preliminary observation no longer unique'=>"UPDATE watch_observations SET correlation_status='manual_review' WHERE event_id='obs-preflight'",
    'initial review timestamp disagrees'=>"UPDATE watch_receipt_reviews SET verified_block_time='2026-09-20T00:10:01+00:00' WHERE event_id='obs-preflight'",
    'solidity block time disagrees'=>"UPDATE watch_solidified_reviews SET solidified_block_time='2026-09-20 00:10:01' WHERE event_id='obs-preflight'",
    'unverified audit block height'=>"UPDATE watch_solidified_reviews SET solidified_block_number=NULL WHERE event_id='obs-preflight'",
    'token contract metadata drift'=>"UPDATE watch_observations SET contract_hex='413333333333333333333333333333333333333333' WHERE event_id='obs-preflight'",
    'recipient wallet drift'=>"UPDATE watch_observations SET receiver_hex='413333333333333333333333333333333333333333' WHERE event_id='obs-preflight'",
    'different declared amount'=>"UPDATE watch_observations SET amount_raw='12000000' WHERE event_id='obs-preflight'",
    'receipt scope changed'=>"UPDATE watch_scan_state SET provider_base='https://untrusted.example' WHERE scope_id='scope-preflight'",
    'locally cancelled invoice'=>"UPDATE payments SET status='cancelled' WHERE payment_id='payment-preflight'",
    'missing immutable invoice fingerprint'=>"UPDATE payments SET asset_fingerprint=NULL WHERE payment_id='payment-preflight'",
    'accept late policy cannot bypass merchant decision'=>"UPDATE payments SET accept_late_payment=1 WHERE payment_id='payment-preflight'",
    'missing invoice expiry'=>"UPDATE payments SET expires_at=NULL WHERE payment_id='payment-preflight'",
    'assignment has changed'=>"UPDATE receiving_addresses SET assigned_payment_id='other_payment' WHERE assigned_payment_id='payment-preflight'",
) as $label=>$sql) {
    $t->run($label.' fails closed without settling',function($t)use($sql) {
        $f=preflightFixture();updateFixture($f,$sql);
        $t->eq('manual_review',assessFixture($f)['status']);
        $t->eq(0,(int)$f['db']->pdo->query('SELECT COUNT(*) FROM transactions')->fetchColumn());
    });
}
$t->run('a second direct-to-wallet order makes address ownership ambiguous',function($t) {
    $f=preflightFixture();
    $before=$f['payments']->findById('payment-preflight')->invoice();
    $invoice=new Invoice(
        'invoice-other','TRON',new TokenAmount('USDT','12500000',6),
        $before->receiverAddress(),'USD','12.50',$before->createdAt(),
        'paid_confirmed'
    );
    $f['payments']->save(new Payment('payment-other','order-other',$invoice));
    $t->eq('manual_review',assessFixture($f)['status']);
});
$t->run('different observed transfer under same chain hash invalidates proof',function($t) {
    $f=preflightFixture();
    updateFixture($f,"INSERT INTO watch_observations(event_id,scope_id,chain_code,token_code,
      transaction_hash,sender_hex,receiver_hex,contract_hex,amount_raw,block_timestamp_ms,
      correlation_status,correlation_reason,matched_payment_id,first_seen_at)
      SELECT 'obs-other',scope_id,chain_code,token_code,transaction_hash,
      sender_hex,receiver_hex,contract_hex,amount_raw,block_timestamp_ms,
      'manual_review','duplicate_hash',NULL,first_seen_at
      FROM watch_observations WHERE event_id='obs-preflight'");
    $t->eq('manual_review',assessFixture($f)['status']);
});
$t->run('already claimed on-chain transaction hash fails Core preflight',function($t) {
    $f=preflightFixture();
    updateFixture($f,"INSERT INTO transactions(chain_code,tx_hash,payment_id,invoice_id,token_code,token_decimals,
      amount_raw,from_address,to_address,block_number,block_time,provider_payload_json,created_at)
      VALUES('TRON','".str_repeat('a',64)."','another-payment','another-invoice','USDT',6,
       '12500000','411111111111111111111111111111111111111111',
       '412222222222222222222222222222222222222222',7,'2026-09-20T00:10:00+00:00',
       '{}','2026-09-20T00:12:00+00:00')");
    $t->eq('manual_review',assessFixture($f)['status']);
    $t->eq(1,(int)$f['db']->pdo->query('SELECT COUNT(*) FROM transactions')->fetchColumn());
});
$t->run('invalid caller payment or transaction identity never enters a payment lock',function($t) {
    $f=preflightFixture();
    $t->eq('manual_review',$f['preflight']->assess('obs-preflight','other','bad-hash')['status']);
    noSettlement($t,$f);
});
exit($t->done());
