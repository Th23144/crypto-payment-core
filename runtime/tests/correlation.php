<?php
require_once dirname(__DIR__) . '/autoload.php';

use CryptoPaymentCore\Chain\IncomingTransferCandidate;
use CryptoPaymentCore\Domain\Invoice\Invoice;
use CryptoPaymentCore\Domain\Payment\Payment;
use CryptoPaymentCore\Domain\Payment\TokenAmount;
use CryptoPaymentCore\Domain\Transaction\Transaction;
use CryptoPaymentRuntime\Asset\ConfiguredAssetRegistry;
use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Database\SqliteDatabase;
use CryptoPaymentRuntime\Discovery\SqliteIncomingTransferCorrelator;
use CryptoPaymentRuntime\ReceivingAddress\SqliteReceivingAddressStore;
use CryptoPaymentRuntime\Repository\SqlitePaymentRepository;
use CryptoPaymentRuntime\Repository\SqliteTransactionRepository;

function correlateFixture(): array {
    $config = new RuntimeConfig(':memory:', '/tmp/unused-watch-only-locks',
        str_repeat('a',32), false, 'https://api.trongrid.io','',
        'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t','','');
    $db = new SqliteDatabase(':memory:');
    $db->migrate();
    $assets = new ConfiguredAssetRegistry($config);
    $asset = $assets->find('TRON','USDT');
    $repo = new SqlitePaymentRepository($db->pdo);
    $addresses = new SqliteReceivingAddressStore($db->pdo, $assets);
    $matcher = new SqliteIncomingTransferCorrelator($db->pdo, $assets);
    return compact('db','asset','assets','repo','addresses','matcher');
}

function correlationPayment(array $f, string $paymentId='pay_a',
                            string $receiver='412222222222222222222222222222222222222222',
                            string $status='waiting_payment',
                            bool $fingerprint=true, bool $partial=false): void {
    $start = new DateTimeImmutable('2026-09-20 00:00:00 UTC');
    $expiry = new DateTimeImmutable('2026-09-20 00:30:00 UTC');
    $invoice = new Invoice(
        'inv_'.$paymentId, 'TRON', new TokenAmount('USDT','12500000',6),
        $receiver, 'USD', '12.50', $start, $status,
        null,null,null,null,null,
        $fingerprint ? $f['asset']->fingerprint() : null, $partial, $expiry
    );
    $f['repo']->save(new Payment($paymentId, 'order_'.$paymentId, $invoice));
}
function correlationAssigned(array $f, string $paymentId='pay_a'):void {
    $start = new DateTimeImmutable('2026-09-20 00:00:00 UTC');
    $f['addresses']->register('TRON','USDT','mainnet',
        '412222222222222222222222222222222222222222',null,$start);
    if ($f['addresses']->reserve('TRON','USDT','mainnet',$paymentId,$start) === null) {
        throw new RuntimeException('Test fixture could not reserve address');
    }
}
function correlationCandidate(array $overrides=[]):IncomingTransferCandidate {
    $default = array(
        'chain'=>'TRON','token'=>'USDT','hash'=>str_repeat('a',64),
        'from'=>'411111111111111111111111111111111111111111',
        'to'=>'412222222222222222222222222222222222222222',
        'contract'=>'41a614f803b6fd780986a42c78ec9c7f77e6ded13c',
        'amount'=>'12500000',
        'time'=>strtotime('2026-09-20 00:10:00 UTC')*1000,
    );
    $v = array_replace($default,$overrides);
    return new IncomingTransferCandidate(
        $v['chain'],$v['token'],$v['hash'],$v['from'],$v['to'],
        $v['contract'],$v['amount'],$v['time']
    );
}
final class CorrelationSuite {
    private int $passed=0;
    private int $failed=0;
    public function run(string $name, callable $fn):void {
        try { $fn($this); $this->passed++;echo "PASS  $name\n"; }
        catch(Throwable $e) { $this->failed++;echo "FAIL  $name: ".$e->getMessage()."\n"; }
    }
    public function same($expected,$actual):void {
        if ($expected!==$actual) throw new RuntimeException('expected '.var_export($expected,true).', got '.var_export($actual,true));
    }
    public function result(string $status,string $reason,array $f,?IncomingTransferCandidate $c=null):void {
        $r=$f['matcher']->correlate($c??correlationCandidate());
        $this->same($status,$r['status']);
        $this->same($reason,$r['reason']);
        if($status!=='matched_pending_verification') {
            $this->same(null,$r['payment_id']);
            $this->same(null,$r['invoice_id']);
        }
    }
    public function finish():int {
        echo "{$this->passed} passed, {$this->failed} failed\n";
        return $this->failed?1:0;
    }
}
$s = new CorrelationSuite();
$s->run('unique one-time assigned receiver correlates an untrusted transfer only to a pending verification',function($t){
    $f=correlateFixture();correlationPayment($f);correlationAssigned($f);
    $before=(int)$f['db']->pdo->query('SELECT COUNT(*) FROM transactions')->fetchColumn();
    $r=$f['matcher']->correlate(correlationCandidate());
    $t->same('matched_pending_verification',$r['status']);
    $t->same('pay_a',$r['payment_id']);
    $t->same('inv_pay_a',$r['invoice_id']);
    $t->same($before,(int)$f['db']->pdo->query('SELECT COUNT(*) FROM transactions')->fetchColumn());
    $t->same('waiting_payment',$f['repo']->findById('pay_a')->status());
});
$s->run('same wallet used by another direct order is ambiguous despite equal amount',function($t){
    $f=correlateFixture();correlationPayment($f);correlationPayment($f,'pay_b');correlationAssigned($f);
    $t->result('manual_review','shared_or_reused_receiving_address',$f);
});
$s->run('same wallet used by a historical paid order is still ambiguous',function($t){
    $f=correlateFixture();correlationPayment($f);correlationPayment($f,'pay_b',status:'paid_confirmed');correlationAssigned($f);
    $t->result('manual_review','shared_or_reused_receiving_address',$f);
});
$s->run('direct recipient with no exclusive allocation never auto-correlates',function($t){
    $f=correlateFixture();correlationPayment($f);
    $t->result('manual_review','missing_exclusive_address_assignment',$f);
});
$s->run('inventory address still available is not an invoice allocation',function($t){
    $f=correlateFixture();correlationPayment($f);
    $f['addresses']->register('TRON','USDT','mainnet','412222222222222222222222222222222222222222',null,new DateTimeImmutable('2026-09-20 UTC'));
    $t->result('manual_review','missing_exclusive_address_assignment',$f);
});
$s->run('address allocated to different payment cannot be guessed into an order',function($t){
    $f=correlateFixture();correlationPayment($f);correlationAssigned($f,'nonexistent_payment');
    $t->result('manual_review','address_assignment_payment_mismatch',$f);
});
$s->run('wrong contract is rejected before any payment ID disclosure',function($t){
    $f=correlateFixture();correlationPayment($f);correlationAssigned($f);
    $t->result('manual_review','untrusted_transfer_fields',$f,correlationCandidate(['contract'=>'413333333333333333333333333333333333333333']));
});
$s->run('wrong network fails closed without using mainnet wallet allocation',function($t){
    $f=correlateFixture();correlationPayment($f);correlationAssigned($f);
    $t->result('manual_review','asset_or_network_not_enabled',$f,correlationCandidate(['chain'=>'TRON_NILE']));
});
$s->run('underpaid or zero-valued transfer cannot correlate',function($t){
    $f=correlateFixture();correlationPayment($f);correlationAssigned($f);
    $t->result('manual_review','amount_below_invoice',$f,correlationCandidate(['amount'=>'12499999']));
    $t->result('manual_review','untrusted_transfer_fields',$f,correlationCandidate(['amount'=>'0']));
});
$s->run('pre-invoice and post-expiry transfer demand merchant review',function($t){
    $f=correlateFixture();correlationPayment($f);correlationAssigned($f);
    $t->result('manual_review','transfer_outside_invoice_window',$f,correlationCandidate(['time'=>strtotime('2026-09-19 23:59:59 UTC')*1000]));
    $t->result('manual_review','transfer_outside_invoice_window',$f,correlationCandidate(['time'=>strtotime('2026-09-20 00:30:01 UTC')*1000]));
});
$s->run('exact inclusive creation and deadline times are candidates, never settlements',function($t){
    $f=correlateFixture();correlationPayment($f);correlationAssigned($f);
    foreach(['2026-09-20 00:00:00 UTC','2026-09-20 00:30:00 UTC'] as $when) {
        $r=$f['matcher']->correlate(correlationCandidate(['time'=>strtotime($when)*1000]));
        $t->same('matched_pending_verification',$r['status']);
    }
    $t->same(0,(int)$f['db']->pdo->query('SELECT COUNT(*) FROM transactions')->fetchColumn());
});
$s->run('locally expired invoice with genuinely on-time chain transfer can still be verified later',function($t){
    $f=correlateFixture();correlationPayment($f,status:'expired');correlationAssigned($f);
    $r=$f['matcher']->correlate(correlationCandidate());
    $t->same('matched_pending_verification',$r['status']);
    $t->same('expired',$f['repo']->findById('pay_a')->status());
    $t->same(0,(int)$f['db']->pdo->query('SELECT COUNT(*) FROM transactions')->fetchColumn());
});
$s->run('previously claimed tx hash cannot be reattributed',function($t){
    $f=correlateFixture();correlationPayment($f);correlationAssigned($f);
    $tx=new Transaction('pay_a','inv_pay_a','TRON',str_repeat('a',64),new TokenAmount('USDT','12500000',6),
        '411111111111111111111111111111111111111111','412222222222222222222222222222222222222222',
        1,new DateTimeImmutable('2026-09-20 00:10:00 UTC'),[],
        new DateTimeImmutable('2026-09-20 00:11:00 UTC'));
    (new SqliteTransactionRepository($f['db']->pdo))->claim($tx);
    $t->result('already_claimed','transaction_already_in_ledger',$f);
});
$s->run('old invoice missing immutable fingerprint requires review',function($t){
    $f=correlateFixture();correlationPayment($f,fingerprint:false);correlationAssigned($f);
    $t->result('manual_review','invoice_asset_fingerprint_mismatch',$f);
});
$s->run('already paid/partially funded invoice cannot correlate another transfer',function($t){
    $f=correlateFixture();correlationPayment($f,status:'paid_confirmed');correlationAssigned($f);
    $t->result('manual_review','invoice_state_or_policy_requires_review',$f);
    $f2=correlateFixture();correlationPayment($f2,partial:true);correlationAssigned($f2);
    $t->result('manual_review','invoice_state_or_policy_requires_review',$f2);
});
$s->run('identical hash emitted twice in one discovery page requires review for both entries',function($t){
    $f=correlateFixture();correlationPayment($f);correlationAssigned($f);
    $rows=$f['matcher']->correlatePage([correlationCandidate(),correlationCandidate(['amount'=>'13000000'])]);
    $t->same(2,count($rows));
    foreach($rows as $row) {
        $t->same('manual_review',$row['status']);
        $t->same('multiple_transfer_events_same_transaction',$row['reason']);
        $t->same(null,$row['payment_id']);
    }
});
$s->run('page with distinct hashes can be correlated independently without any mutation',function($t){
    $f=correlateFixture();correlationPayment($f);correlationAssigned($f);
    $r=$f['matcher']->correlatePage([correlationCandidate(),correlationCandidate(['hash'=>str_repeat('b',64)])]);
    $t->same(2,count($r));
    $t->same('matched_pending_verification',$r[0]['status']);
    $t->same('matched_pending_verification',$r[1]['status']);
    $t->same(0,(int)$f['db']->pdo->query('SELECT COUNT(*) FROM transactions')->fetchColumn());
});
exit($s->finish());
