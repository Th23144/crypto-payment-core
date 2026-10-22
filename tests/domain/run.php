<?php
require_once dirname(__DIR__, 2) . '/core/autoload.php';

use CryptoPaymentCore\Application\Command\CreatePayment;
use CryptoPaymentCore\Application\Command\SubmitTransaction;
use CryptoPaymentCore\Application\PaymentApplicationService;
use CryptoPaymentCore\Chain\ChainVerifier;
use CryptoPaymentCore\Chain\VerificationRequest;
use CryptoPaymentCore\Chain\VerificationResult;
use CryptoPaymentCore\Contracts\Clock;
use CryptoPaymentCore\Contracts\EventPublisher;
use CryptoPaymentCore\Contracts\LockManager;
use CryptoPaymentCore\Contracts\PaymentRepository;
use CryptoPaymentCore\Contracts\TransactionRepository;
use CryptoPaymentCore\Contracts\VerifierRegistry;
use CryptoPaymentCore\Domain\Event\DomainEvent;
use CryptoPaymentCore\Domain\Exception\TransactionConflict;
use CryptoPaymentCore\Domain\Invoice\InvoiceStatus;
use CryptoPaymentCore\Domain\Payment\Payment;
use CryptoPaymentCore\Domain\Payment\TokenAmount;
use CryptoPaymentCore\Domain\Transaction\Transaction;

final class MemoryPayments implements PaymentRepository {
    /** @var array<string,Payment> */ public array $byId = array();
    public function findById(string $paymentId): ?Payment { return $this->byId[$paymentId] ?? null; }
    public function findByExternalReference(string $externalReference): ?Payment {
        foreach ($this->byId as $payment) if ($payment->externalReference() === $externalReference) return $payment;
        return null;
    }
    public function save(Payment $payment): void { $this->byId[$payment->id()] = $payment; }
}

final class MemoryTransactions implements TransactionRepository {
    /** @var array<string,Transaction> */ public array $rows = array();
    public function findByChainAndHash(string $chainCode, string $hash): ?Transaction {
        return $this->rows[strtoupper($chainCode) . ':' . strtolower($hash)] ?? null;
    }
    public function claim(Transaction $transaction): void {
        $key = strtoupper($transaction->chainCode()) . ':' . strtolower($transaction->hash());
        if (isset($this->rows[$key])) {
            if ($this->rows[$key]->paymentId() !== $transaction->paymentId()) {
                throw new TransactionConflict($this->rows[$key]->paymentId());
            }
            return;
        }
        $this->rows[$key] = $transaction;
    }
}

final class MemoryLockManager implements LockManager {
    public array $scopes = array();
    public int $depth = 0;
    public function synchronized(string $scope, callable $callback) {
        $this->scopes[] = $scope;
        $this->depth++;
        try { return $callback(); }
        finally { $this->depth--; }
    }
}

final class FrozenClock implements Clock {
    public function __construct(public DateTimeImmutable $value) {}
    public function now(): DateTimeImmutable { return $this->value; }
}

final class MemoryEvents implements EventPublisher {
    /** @var DomainEvent[] */ public array $events = array();
    public function publish(DomainEvent $event): void { $this->events[] = $event; }
}

final class QueueVerifier implements ChainVerifier {
    /** @var VerificationResult[] */ public array $queue = array();
    public array $requests = array();
    public ?MemoryLockManager $locks = null;
    public array $lockDepthDuringVerify = array();
    public function verify(VerificationRequest $request): VerificationResult {
        $this->requests[] = $request;
        if ($this->locks) $this->lockDepthDuringVerify[] = $this->locks->depth;
        if (!$this->queue) throw new RuntimeException('No verification result queued.');
        return array_shift($this->queue);
    }
}

final class SingleVerifierRegistry implements VerifierRegistry {
    public function __construct(private readonly ChainVerifier $verifier) {}
    public function forAsset(string $chainCode, string $tokenCode): ChainVerifier { return $this->verifier; }
}

final class DomainSuite {
    private int $passed = 0;
    private int $failed = 0;
    public function run(string $name, callable $fn): void {
        try { $fn($this); $this->passed++; echo "PASS  {$name}\n"; }
        catch (Throwable $e) { $this->failed++; echo "FAIL  {$name}\n      {$e->getMessage()}\n"; }
    }
    public function same($expected, $actual, string $message = ''): void {
        if ($expected !== $actual) throw new RuntimeException(($message ? $message . ' — ' : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
    public function true($actual, string $message = ''): void { $this->same(true, $actual, $message); }
    public function finish(): int { echo "\n{$this->passed} passed, {$this->failed} failed\n"; return $this->failed ? 1 : 0; }
}

function fixture(): array {
    $payments = new MemoryPayments();
    $transactions = new MemoryTransactions();
    $locks = new MemoryLockManager();
    $clock = new FrozenClock(new DateTimeImmutable('2026-09-21 18:00:00 UTC'));
    $events = new MemoryEvents();
    $verifier = new QueueVerifier();
    $verifier->locks = $locks;
    $service = new PaymentApplicationService($payments, $transactions, $locks, $clock, $events, new SingleVerifierRegistry($verifier));
    return compact('payments', 'transactions', 'locks', 'clock', 'events', 'verifier', 'service');
}

function create(PaymentApplicationService $service, string $paymentId = 'pay_1', string $invoiceId = 'inv_1', string $external = 'order_1001'): Payment {
    return $service->create(new CreatePayment(
        $paymentId, $invoiceId, $external, 'TRON', 'USDT', 6, '12500000',
        '412222222222222222222222222222222222222222', 'USD', '12.500000'
    ))->payment;
}

function verified(string $amount = '12500000'): VerificationResult {
    return VerificationResult::fromArray(array(
        'ok' => true,
        'amount_raw' => $amount,
        'from_address' => '411111111111111111111111111111111111111111',
        'to_address' => '412222222222222222222222222222222222222222',
        'block_number' => 76543210,
        'block_timestamp' => '2026-09-21 18:10:00',
        'raw_response' => array('fixture' => true),
    ));
}

$s = new DomainSuite();
$s->run('payment domain boots without WordPress or WooCommerce', function ($t) {
    $t->same(false, function_exists('get_option'));
    $t->same(false, class_exists('WC_Order'));
});
$s->run('generic token amount avoids binary floating point and rounds half up', function ($t) {
    $a = TokenAmount::fromDecimal('USDT', '12.3456789', 6);
    $t->same('12345679', $a->raw());
    $t->same('12.345679', $a->decimal());
});
$s->run('create produces reusable payment and invoice', function ($t) {
    $f = fixture();
    $result = $f['service']->create(new CreatePayment('pay_1','inv_1','order_1','TRON','USDT',6,'12500000','41abc','USD','12.500000'));
    $t->true($result->ok);
    $t->same('payment_created', $result->code);
    $t->same(InvoiceStatus::WAITING_PAYMENT, $result->payment->status());
    $t->same('12500000', $result->payment->invoice()->expectedAmount()->raw());
    $t->same('payment.created', $f['events']->events[0]->name);
});
$s->run('create is idempotent for the external commerce reference', function ($t) {
    $f = fixture();
    $first = create($f['service']);
    $second = $f['service']->create(new CreatePayment('pay_other','inv_other','order_1001','TRON','USDT',6,'12500000','41x','USD','12.500000'));
    $t->same('payment_reused', $second->code);
    $t->same($first->id(), $second->payment->id());
    $t->same(1, count($f['payments']->byId));
});
$s->run('create → verify → settle completes without WordPress', function ($t) {
    $f = fixture();
    $payment = create($f['service']);
    $f['verifier']->queue[] = verified();
    $tx = str_repeat('a', 64);
    $result = $f['service']->submit(new SubmitTransaction($payment->id(), $tx));
    $t->true($result->ok);
    $t->same('payment_confirmed', $result->code);
    $t->same(InvoiceStatus::PAID_CONFIRMED, $result->payment->status());
    $t->same($tx, $result->payment->invoice()->transactionHash());
    $t->same('12500000', $result->payment->invoice()->paidAmount()->raw());
    $t->same('payment.confirmed', end($f['events']->events)->name);
    $stored = $f['transactions']->findByChainAndHash('TRON', $tx);
    $t->same($payment->id(), $stored->paymentId());
    $t->same('2026-09-21 18:10:00', $stored->blockTime()->format('Y-m-d H:i:s'));
});
$s->run('network verification executes outside payment lock', function ($t) {
    $f = fixture();
    $payment = create($f['service']);
    $f['verifier']->queue[] = verified();
    $f['service']->submit(new SubmitTransaction($payment->id(), str_repeat('b', 64)));
    $t->same(array(0), $f['verifier']->lockDepthDuringVerify);
});
$s->run('retryable provider result leaves invoice state unchanged', function ($t) {
    $f = fixture();
    $payment = create($f['service']);
    $f['verifier']->queue[] = VerificationResult::fromArray(array('ok'=>false,'code'=>'tron_api_error'));
    $result = $f['service']->submit(new SubmitTransaction($payment->id(), str_repeat('c', 64)));
    $t->same(false, $result->ok);
    $t->same(true, $result->retryable);
    $t->same(InvoiceStatus::WAITING_PAYMENT, $result->payment->status());
    $t->same(0, count($f['transactions']->rows));
});
$s->run('deterministic chain failure becomes verification_failed and remains retryable', function ($t) {
    $f = fixture();
    $payment = create($f['service']);
    $f['verifier']->queue[] = VerificationResult::fromArray(array('ok'=>false,'code'=>'amount_too_low'));
    $result = $f['service']->submit(new SubmitTransaction($payment->id(), str_repeat('d', 64)));
    $t->same('amount_too_low', $result->code);
    $t->same(true, $result->retryable);
    $t->same(InvoiceStatus::VERIFICATION_FAILED, $result->payment->status());
    $t->same('amount_too_low', $result->payment->invoice()->failureCode());
});
$s->run('unknown verification anomaly fails closed into manual review', function ($t) {
    $f = fixture();
    $payment = create($f['service']);
    $f['verifier']->queue[] = VerificationResult::fromArray(array('ok'=>false,'code'=>'unexpected_provider_shape'));
    $result = $f['service']->submit(new SubmitTransaction($payment->id(), str_repeat('e', 64)));
    $t->same('manual_review', $result->code);
    $t->same(false, $result->retryable);
    $t->same(InvoiceStatus::MANUAL_REVIEW, $result->payment->status());
});
$s->run('same confirmed transaction is idempotent and does not call verifier again', function ($t) {
    $f = fixture();
    $payment = create($f['service']);
    $f['verifier']->queue[] = verified();
    $tx = str_repeat('f', 64);
    $first = $f['service']->submit(new SubmitTransaction($payment->id(), $tx));
    $second = $f['service']->submit(new SubmitTransaction($payment->id(), $tx));
    $t->same('payment_confirmed', $first->code);
    $t->same('payment_already_confirmed', $second->code);
    $t->same(1, count($f['verifier']->requests));
    $t->same(1, count($f['transactions']->rows));
});
$s->run('confirmed payment rejects a different transaction reference', function ($t) {
    $f = fixture();
    $payment = create($f['service']);
    $f['verifier']->queue[] = verified();
    $f['service']->submit(new SubmitTransaction($payment->id(), str_repeat('1', 64)));
    $second = $f['service']->submit(new SubmitTransaction($payment->id(), str_repeat('2', 64)));
    $t->same('manual_review', $second->code);
    $t->same(false, $second->ok);
    $t->same(1, count($f['verifier']->requests));
});
$s->run('transaction replay across payments is blocked before provider I/O', function ($t) {
    $f = fixture();
    $p1 = create($f['service'], 'pay_1', 'inv_1', 'order_1');
    $p2 = create($f['service'], 'pay_2', 'inv_2', 'order_2');
    $tx = str_repeat('3', 64);
    $f['verifier']->queue[] = verified();
    $f['service']->submit(new SubmitTransaction($p1->id(), $tx));
    $requestsBefore = count($f['verifier']->requests);
    $replay = $f['service']->submit(new SubmitTransaction($p2->id(), $tx));
    $t->same('duplicate_tx', $replay->code);
    $t->same(InvoiceStatus::VERIFICATION_FAILED, $replay->payment->status());
    $t->same($requestsBefore, count($f['verifier']->requests));
});
$s->run('transaction repository claim also protects against post-verification race', function ($t) {
    $f = fixture();
    $p1 = create($f['service'], 'pay_1', 'inv_1', 'order_1');
    $p2 = create($f['service'], 'pay_2', 'inv_2', 'order_2');
    $tx = str_repeat('4', 64);
    $foreign = new Transaction(
        $p1->id(), $p1->invoice()->id(), 'TRON', $tx,
        new TokenAmount('USDT','12500000',6), '', $p1->invoice()->receiverAddress(), null, null, array(), $f['clock']->now()
    );
    $f['verifier']->queue[] = verified();
    // Simulate a race after preflight: verifier callback claims the tx for p1.
    $original = $f['verifier'];
    $f['verifier']->queue = array();
    $raceVerifier = new class($f['transactions'], $foreign, $f['locks']) implements ChainVerifier {
        public function __construct(private MemoryTransactions $repo, private Transaction $foreign, private MemoryLockManager $locks) {}
        public function verify(VerificationRequest $request): VerificationResult {
            if ($this->locks->depth !== 0) throw new RuntimeException('provider called under lock');
            $this->repo->claim($this->foreign);
            return verified();
        }
    };
    $service = new PaymentApplicationService($f['payments'], $f['transactions'], $f['locks'], $f['clock'], $f['events'], new SingleVerifierRegistry($raceVerifier));
    $result = $service->submit(new SubmitTransaction($p2->id(), $tx));
    $t->same('duplicate_tx', $result->code);
    $t->same(InvoiceStatus::VERIFICATION_FAILED, $result->payment->status());
});
$s->run('cancelled invoice cannot settle', function ($t) {
    $f = fixture();
    $payment = create($f['service']);
    $payment->invoice()->cancel();
    $f['payments']->save($payment);
    $result = $f['service']->submit(new SubmitTransaction($payment->id(), str_repeat('5', 64)));
    $t->same('payment_cancelled', $result->code);
    $t->same(0, count($f['verifier']->requests));
});

$s->run('partial payments aggregate across independently verified transactions', function ($t) {
    $f=fixture();
    $payment=$f['service']->create(new CreatePayment(
        'pay_partial','inv_partial','order_partial','TRON','USDT',6,'12500000',
        '412222222222222222222222222222222222222222','USD','12.50',
        true,null,false,true
    ))->payment;

    $f['verifier']->queue[]=verified('5000000');
    $first=$f['service']->submit(new SubmitTransaction($payment->id(),str_repeat('6',64)));
    $t->same('payment_partially_paid',$first->code);
    $t->same(InvoiceStatus::PARTIALLY_PAID,$first->payment->status());
    $t->same('5000000',$first->payment->invoice()->paidAmount()->raw());
    $t->same('7500000',$first->payment->invoice()->remainingAmountRaw());
    $t->same('1',$f['verifier']->requests[0]->expectedAmountRaw);

    $f['verifier']->queue[]=verified('7500000');
    $second=$f['service']->submit(new SubmitTransaction($payment->id(),str_repeat('7',64)));
    $t->same('payment_confirmed',$second->code);
    $t->same(InvoiceStatus::PAID_CONFIRMED,$second->payment->status());
    $t->same('12500000',$second->payment->invoice()->paidAmount()->raw());
    $t->same(2,count($f['transactions']->rows));
});
$s->run('replaying an already-applied partial transaction is idempotent without provider I/O', function ($t) {
    $f=fixture();
    $payment=$f['service']->create(new CreatePayment(
        'pay_partial','inv_partial','order_partial','TRON','USDT',6,'12500000',
        '412222222222222222222222222222222222222222','USD','12.50',true
    ))->payment;
    $tx=str_repeat('8',64);
    $f['verifier']->queue[]=verified('5000000');
    $f['service']->submit(new SubmitTransaction($payment->id(),$tx));
    $requests=count($f['verifier']->requests);
    $again=$f['service']->submit(new SubmitTransaction($payment->id(),$tx));
    $t->same('transaction_already_applied',$again->code);
    $t->same($requests,count($f['verifier']->requests));
    $t->same('5000000',$again->payment->invoice()->paidAmount()->raw());
});
$s->run('earlier accepted partial transaction stays idempotent after payment completes', function ($t) {
    $f=fixture();
    $payment=$f['service']->create(new CreatePayment(
        'pay_partial_replay','inv_partial_replay','order_partial_replay','TRON','USDT',6,'12500000',
        '412222222222222222222222222222222222222222','USD','12.50',true
    ))->payment;
    $a=str_repeat('a',64);
    $b=str_repeat('b',64);
    $f['verifier']->queue[]=verified('5000000');
    $f['service']->submit(new SubmitTransaction($payment->id(),$a));
    $f['verifier']->queue[]=verified('7500000');
    $finished=$f['service']->submit(new SubmitTransaction($payment->id(),$b));
    $t->same('payment_confirmed',$finished->code);
    $requests=count($f['verifier']->requests);
    $replay=$f['service']->submit(new SubmitTransaction($payment->id(),$a));
    $t->same('transaction_already_applied',$replay->code);
    $t->same(true,$replay->ok);
    $t->same(InvoiceStatus::PAID_CONFIRMED,$replay->payment->status());
    $t->same('12500000',$replay->payment->invoice()->paidAmount()->raw());
    $t->same(2,count($f['transactions']->rows));
    $t->same($requests,count($f['verifier']->requests));
});
$s->run('Core rejects malformed success amounts without reinterpreting digits', function ($t) {
    foreach (array('-1','1.5','1e6','12abc34','0') as $bad) {
        $f=fixture();
        $payment=create($f['service']);
        $f['verifier']->queue[]=verified($bad);
        $outcome=$f['service']->submit(new SubmitTransaction($payment->id(),str_repeat('c',64)));
        $t->same('manual_review',$outcome->code,'invalid amount '.$bad);
        $t->same(InvoiceStatus::MANUAL_REVIEW,$outcome->payment->status(),'invalid amount '.$bad);
        $t->same(0,count($f['transactions']->rows),'invalid amount '.$bad);
    }
});
$s->run('overpayment can be tracked explicitly without changing legacy default behavior', function ($t) {
    $f=fixture();
    $tracked=$f['service']->create(new CreatePayment(
        'pay_over','inv_over','order_over','TRON','USDT',6,'12500000',
        '412222222222222222222222222222222222222222','USD','12.50',
        false,null,false,true
    ))->payment;
    $f['verifier']->queue[]=verified('13000000');
    $r=$f['service']->submit(new SubmitTransaction($tracked->id(),str_repeat('9',64)));
    $t->same('payment_overpaid',$r->code);
    $t->same(InvoiceStatus::PAID_OVERPAID,$r->payment->status());

    $legacy=create($f['service'],'pay_legacy_over','inv_legacy_over','order_legacy_over');
    $f['verifier']->queue[]=verified('13000000');
    $legacyResult=$f['service']->submit(new SubmitTransaction($legacy->id(),str_repeat('a',64)));
    $t->same(InvoiceStatus::PAID_CONFIRMED,$legacyResult->payment->status());
});
$s->run('expired invoice is visible on refresh and late funds fail closed after being claimed', function ($t) {
    $f=fixture();
    $payment=$f['service']->create(new CreatePayment(
        'pay_exp','inv_exp','order_exp','TRON','USDT',6,'12500000',
        '412222222222222222222222222222222222222222','USD','12.50',
        true,300,false,true
    ))->payment;
    $f['clock']->value=new DateTimeImmutable('2026-09-21 18:06:00 UTC');
    $expired=$f['service']->refresh($payment->id());
    $t->same(InvoiceStatus::EXPIRED,$expired->status());

    $f['verifier']->queue[]=verified('12500000');
    $late=$f['service']->submit(new SubmitTransaction($payment->id(),str_repeat('b',64)));
    $t->same('late_payment',$late->code);
    $t->same(InvoiceStatus::LATE_PAYMENT,$late->payment->status());
    $t->same('12500000',$late->payment->invoice()->paidAmount()->raw());
    $t->same(1,count($f['transactions']->rows));
});
$s->run('merchant can explicitly accept a late payment', function ($t) {
    $f=fixture();
    $payment=$f['service']->create(new CreatePayment(
        'pay_late_ok','inv_late_ok','order_late_ok','TRON','USDT',6,'12500000',
        '412222222222222222222222222222222222222222','USD','12.50',
        false,300,true,false
    ))->payment;
    $f['clock']->value=new DateTimeImmutable('2026-09-21 18:06:00 UTC');
    $f['verifier']->queue[]=verified('12500000');
    $late=$f['service']->submit(new SubmitTransaction($payment->id(),str_repeat('c',64)));
    $t->same('payment_confirmed',$late->code);
    $t->same(InvoiceStatus::PAID_CONFIRMED,$late->payment->status());
});

$s->run('minimum partial floor rejects dust but allows final remainder below the floor', function ($t) {
    $f=fixture();
    $payment=$f['service']->create(new CreatePayment(
        'pay_floor','inv_floor','order_floor','TRON','USDT',6,'100',
        '412222222222222222222222222222222222222222','USD','1.00',
        true,null,false,false,'30'
    ))->payment;
    $t->same('30',$payment->invoice()->minimumNextTransactionRaw());

    $f['verifier']->queue[]=verified('29');
    $dust=$f['service']->submit(new SubmitTransaction($payment->id(),str_repeat('d',64)));
    $t->same('partial_below_minimum',$dust->code);
    $t->same(0,count($f['transactions']->rows));

    $f['verifier']->queue[]=verified('70');
    $first=$f['service']->submit(new SubmitTransaction($payment->id(),str_repeat('e',64)));
    $t->same('payment_partially_paid',$first->code);
    $t->same('30',$first->payment->invoice()->remainingAmountRaw());

    $f['verifier']->queue[]=verified('30');
    $second=$f['service']->submit(new SubmitTransaction($payment->id(),str_repeat('f',64)));
    $t->same('payment_confirmed',$second->code);
});
$s->run('grace period extends effective expiry without changing nominal expiry', function ($t) {
    $f=fixture();
    $payment=$f['service']->create(new CreatePayment(
        'pay_grace','inv_grace','order_grace','TRON','USDT',6,'12500000',
        '412222222222222222222222222222222222222222','USD','12.50',
        false,300,false,false,null,120
    ))->payment;
    $t->same('2026-09-21T18:05:00+00:00',$payment->invoice()->expiresAt()->format(DATE_ATOM));
    $t->same('2026-09-21T18:07:00+00:00',$payment->invoice()->effectiveExpiresAt()->format(DATE_ATOM));

    $f['clock']->value=new DateTimeImmutable('2026-09-21 18:06:30 UTC');
    $within=$f['service']->refresh($payment->id());
    $t->same(InvoiceStatus::WAITING_PAYMENT,$within->status());

    $f['clock']->value=new DateTimeImmutable('2026-09-21 18:07:01 UTC');
    $after=$f['service']->refresh($payment->id());
    $t->same(InvoiceStatus::EXPIRED,$after->status());
});


// Issue #11: for expiring invoices the confirmed chain block timestamp is
// authoritative; provider/worker processing time is NOT transfer time.
$s->run('on-time confirmed transfer settles despite delayed verification after expiry', function ($t) {
    $f=fixture();
    $payment=$f['service']->create(new CreatePayment(
        'pay_ontime_delayed','inv_ontime_delayed','order_ontime_delayed',
        'TRON','USDT',6,'12500000',
        '412222222222222222222222222222222222222222','USD','12.50',
        false,300,false,false
    ))->payment;
    $f['clock']->value=new DateTimeImmutable('2026-09-21 19:00:00 UTC');
    $f['verifier']->queue[]=VerificationResult::fromArray(array_merge(
        verified()->toArray(), array('block_timestamp'=>'2026-09-21 18:03:00')
    ));
    $result=$f['service']->submit(new SubmitTransaction($payment->id(),str_repeat('8',64)));
    $t->same('payment_confirmed',$result->code);
    $t->same(InvoiceStatus::PAID_CONFIRMED,$result->payment->status());
    $t->same(1,count($f['transactions']->rows));
});
$s->run('chain transfer after invoice expiry stays late_payment and is never confirmed as on time', function ($t) {
    $f=fixture();
    $payment=$f['service']->create(new CreatePayment(
        'pay_actual_late','inv_actual_late','order_actual_late',
        'TRON','USDT',6,'12500000',
        '412222222222222222222222222222222222','USD','12.50',
        false,300,false,false
    ))->payment;
    $f['clock']->value=new DateTimeImmutable('2026-09-21 19:00:00 UTC');
    $f['verifier']->queue[]=VerificationResult::fromArray(array_merge(
        verified()->toArray(), array('block_timestamp'=>'2026-09-21 18:06:00')
    ));
    $result=$f['service']->submit(new SubmitTransaction($payment->id(),str_repeat('7',64)));
    $t->same(false,$result->ok);
    $t->same('late_payment',$result->code);
    $t->same(InvoiceStatus::LATE_PAYMENT,$result->payment->status());
    $t->same(1,count($f['transactions']->rows), 'late funds must be recorded, not ignored');
});
$s->run('missing chain block timestamp cannot settle an expiring invoice', function ($t) {
    $f=fixture();
    $payment=$f['service']->create(new CreatePayment(
        'pay_without_time','inv_without_time','order_without_time',
        'TRON','USDT',6,'12500000',
        '412222222222222222222222222222222222','USD','12.50',
        false,300,false,false
    ))->payment;
    $f['verifier']->queue[]=VerificationResult::fromArray(array_merge(
        verified()->toArray(), array('block_timestamp'=>null)
    ));
    $result=$f['service']->submit(new SubmitTransaction($payment->id(),str_repeat('6',64)));
    $t->same(false,$result->ok);
    $t->same('manual_review',$result->code);
    $t->same(InvoiceStatus::MANUAL_REVIEW,$result->payment->status());
    $t->same(0,count($f['transactions']->rows));
});
$s->run('pre-invoice on-chain proof cannot be reused inside verifier clock tolerance', function ($t) {
    $f=fixture();
    $payment=$f['service']->create(new CreatePayment(
        'pay_too_early','inv_too_early','order_too_early',
        'TRON','USDT',6,'12500000',
        '412222222222222222222222222222222222222222','USD','12.50',
        false,300,false,false
    ))->payment;
    $f['verifier']->queue[]=VerificationResult::fromArray(array_merge(
        verified()->toArray(), array('block_timestamp'=>'2026-09-21 17:59:30')
    ));
    $result=$f['service']->submit(new SubmitTransaction($payment->id(),str_repeat('5',64)));
    $t->same(false,$result->ok);
    $t->same('manual_review',$result->code);
    $t->same(InvoiceStatus::MANUAL_REVIEW,$result->payment->status());
    $t->same(0,count($f['transactions']->rows));
});

exit($s->finish());
