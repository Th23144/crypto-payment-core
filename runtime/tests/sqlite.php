<?php
require_once dirname(__DIR__) . '/autoload.php';

if (!extension_loaded('pdo_sqlite')) {
    echo "SKIP  SQLite integration tests (pdo_sqlite not installed in this execution environment)\n";
    exit(0);
}

use CryptoPaymentCore\Application\Command\CreatePayment;
use CryptoPaymentCore\Application\Command\SubmitTransaction;
use CryptoPaymentCore\Application\PaymentApplicationService;
use CryptoPaymentCore\Chain\ChainVerifier;
use CryptoPaymentCore\Chain\VerificationRequest;
use CryptoPaymentCore\Chain\VerificationResult;
use CryptoPaymentCore\Contracts\EventPublisher;
use CryptoPaymentCore\Contracts\VerifierRegistry;
use CryptoPaymentCore\Domain\Event\DomainEvent;
use CryptoPaymentRuntime\Database\SqliteDatabase;
use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Asset\ConfiguredAssetRegistry;
use CryptoPaymentRuntime\Event\SqliteOutboxPublisher;
use CryptoPaymentRuntime\Lock\SqliteTransactionalLockManager;
use CryptoPaymentRuntime\Repository\SqliteIdempotencyStore;
use CryptoPaymentRuntime\Repository\SqlitePaymentRepository;
use CryptoPaymentRuntime\Repository\SqliteTransactionRepository;
use CryptoPaymentRuntime\Quote\SqliteQuoteStore;
use CryptoPaymentCore\Quote\Quote;
use CryptoPaymentRuntime\ReceivingAddress\SqliteReceivingAddressStore;
use CryptoPaymentRuntime\ReceivingAddress\SqliteReceivingAddressDerivationStore;
use CryptoPaymentRuntime\Support\SystemClock;
use CryptoPaymentRuntime\Checkout\CheckoutSession;
use CryptoPaymentRuntime\Checkout\SqliteCheckoutSessionStore;

final class V implements ChainVerifier {
    public function verify(VerificationRequest $r): VerificationResult {
        return VerificationResult::fromArray([
            'ok'=>true,'amount_raw'=>'12500000','from_address'=>'411111111111111111111111111111111111111111',
            'to_address'=>$r->receiverAddress,'block_number'=>123,'block_timestamp'=>'2026-09-21 20:01:00','raw_response'=>['fixture'=>true]
        ]);
    }
}
final class R implements VerifierRegistry { public function forAsset(string $c,string $t): ChainVerifier{return new V();} }
final class Boom implements EventPublisher { public function publish(DomainEvent $e): void { throw new RuntimeException('event write failed'); } }

function ok(bool $cond,string $name):void{if(!$cond)throw new RuntimeException($name);echo "PASS  $name\n";}
$dir=sys_get_temp_dir().'/cpc-sqlite-'.bin2hex(random_bytes(5));mkdir($dir,0700,true);
$db=new SqliteDatabase($dir.'/db.sqlite');$db->migrate();
$payments=new SqlitePaymentRepository($db->pdo);$tx=new SqliteTransactionRepository($db->pdo);$locks=new SqliteTransactionalLockManager($dir.'/locks',$db->pdo);$clock=new SystemClock();$events=new SqliteOutboxPublisher($db->pdo);
$service=new PaymentApplicationService($payments,$tx,$locks,$clock,$events,new R());
$p=$service->create(new CreatePayment('pay_sql','inv_sql','order_sql','TRON','USDT',6,'12500000','412222222222222222222222222222222222222222','USD','12.50'))->payment;
ok($payments->findById('pay_sql')!==null,'SQLite persists created payment');
$result=$service->submit(new SubmitTransaction('pay_sql',str_repeat('a',64)));
ok($result->ok && $result->payment->status()==='paid_confirmed','SQLite-backed Core settles payment');
$reloaded=(new SqlitePaymentRepository($db->pdo))->findById('pay_sql');
ok($reloaded!==null && $reloaded->status()==='paid_confirmed' && $reloaded->invoice()->transactionHash()===str_repeat('a',64),'payment survives repository reconstruction');
ok($tx->findByChainAndHash('TRON',str_repeat('a',64))?->paymentId()==='pay_sql','transaction claim is durable');
$count=(int)$db->pdo->query('SELECT COUNT(*) FROM outbox_events')->fetchColumn();
ok($count===2,'created and confirmed events are durable in outbox');
$idem=new SqliteIdempotencyStore($db->pdo);$idem->put('idem-1','abc','pay_sql',(new DateTimeImmutable('now'))->format(DATE_ATOM));
ok($idem->get('idem-1')['payment_id']==='pay_sql','idempotency record is durable');

$addresses=new SqliteReceivingAddressStore($db->pdo);
$registered=$addresses->register('TRON','USDT','mainnet','412222222222222222222222222222222222222222','sqlite-pool',new DateTimeImmutable('now'));
ok($registered['status']==='available','receiving address inventory persists available address');
$assigned=$addresses->reserve('TRON','USDT','mainnet','pay_address_test',new DateTimeImmutable('now'));
ok($assigned!==null && $assigned['assigned_payment_id']==='pay_address_test','receiving address reservation is durable');
ok($addresses->reserve('TRON','USDT','mainnet','pay_address_test_2',new DateTimeImmutable('now'))===null,'assigned receiving address is not reused');
$bulk=$addresses->registerMany('TRON','USDT','mainnet',[
    ['address'=>'413333333333333333333333333333333333333333','label'=>'bulk-1'],
    ['address'=>'414444444444444444444444444444444444444444','label'=>'bulk-2'],
],new DateTimeImmutable('now'));
ok($bulk['created']===2 && $bulk['existing']===0,'SQLite bulk receiving-address import is durable');
$counts=$addresses->counts('TRON','USDT');
ok($counts['available']===2 && $counts['assigned']===1 && $counts['total']===3,'SQLite receiving-address counts reflect inventory state');
$summaries=$addresses->summaries();
ok(count($summaries)===1 && $summaries[0]['available']===2 && $summaries[0]['assigned']===1,'SQLite receiving-address grouped summary is durable');


// Network is part of the persistence identity, even for the same public address.
$multi=$addresses->register('TRON','USDT','testnet','412222222222222222222222222222222222222222','other-network',new DateTimeImmutable('now'));
ok($multi['network']==='testnet' && $multi['status']==='available','receiving-address uniqueness includes network and preserves old assignment');
$main=$addresses->counts('TRON','USDT','mainnet');$testnet=$addresses->counts('TRON','USDT','testnet');
ok($main['assigned']===1 && $testnet['available']===1,'network-scoped inventory does not cross-allocate');

// Exercise a database originally created by the V1 inventory schema.
$legacy=new SqliteDatabase($dir.'/legacy-inventory.sqlite');
$legacy->pdo->exec("CREATE TABLE receiving_addresses (
 address_id TEXT PRIMARY KEY, chain_code TEXT NOT NULL,asset_code TEXT NOT NULL,
 network_code TEXT NOT NULL,address TEXT NOT NULL,label TEXT NULL,
 status TEXT NOT NULL DEFAULT 'available',assigned_payment_id TEXT NULL,
 created_at TEXT NOT NULL,assigned_at TEXT NULL,retired_at TEXT NULL,
 UNIQUE(chain_code,asset_code,address))");
$legacy->pdo->prepare("INSERT INTO receiving_addresses(
 address_id,chain_code,asset_code,network_code,address,label,status,assigned_payment_id,created_at,assigned_at,retired_at
) VALUES('old-1','TRON','USDT','mainnet',:addr,'legacy','assigned','pay_old','2026-01-01','2026-01-02',NULL)")
    ->execute([':addr'=>'41'.str_repeat('A',40)]);
$legacy->migrate();
$old=(new SqliteReceivingAddressStore($legacy->pdo))->findByPaymentId('pay_old');
ok($old!==null && $old['address']==='41'.str_repeat('A',40) && $old['status']==='assigned',
  'old inventory schema migrates without losing assigned address history');
$registry=new ConfiguredAssetRegistry(new RuntimeConfig(
  $dir.'/legacy-inventory.sqlite',$dir.'/legacy-locks','0123456789abcdef0123456789abcdef',false,
  'https://api.trongrid.io','','TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t','',''
));
$migratedStore=new SqliteReceivingAddressStore($legacy->pdo,$registry);
$migratedStore->ensureCanonicalInventory();
$normalized=$migratedStore->findByPaymentId('pay_old');
ok($normalized['address']==='41'.str_repeat('a',40) && $normalized['status']==='assigned',
  'historical receiving addresses are canonicalized without recycling assignments');

$collision=new SqliteDatabase($dir.'/duplicate-inventory.sqlite');$collision->migrate();
$ins=$collision->pdo->prepare("INSERT INTO receiving_addresses(
 address_id,chain_code,asset_code,network_code,address,status,created_at
) VALUES(:id,'TRON','USDT','mainnet',:address,'available','2026-01-01')");
$ins->execute([':id'=>'dupe-1',':address'=>'41'.str_repeat('A',40)]);
$ins->execute([':id'=>'dupe-2',':address'=>'41'.str_repeat('a',40)]);
$failed=false;
try{(new SqliteReceivingAddressStore($collision->pdo,$registry))->ensureCanonicalInventory();}
catch(RuntimeException $e){$failed=str_contains($e->getMessage(),'duplicate canonical receivers');}
ok($failed && (int)$collision->pdo->query('SELECT COUNT(*) FROM receiving_addresses')->fetchColumn()===2,
  'historical canonical duplicates fail closed without deleting or reassigning existing rows');

$derivations=new SqliteReceivingAddressDerivationStore($db->pdo);
$derivation=$derivations->initialize('BITCOIN','BTC','mainnet',str_repeat('a',64),new DateTimeImmutable('2026-10-06T10:30:00+00:00'));
ok($derivation['next_index']===0 && $derivation['descriptor_fingerprint']===str_repeat('a',64),'SQLite descriptor derivation cursor initializes without storing descriptor material');
ok($derivations->advance('BITCOIN','BTC','mainnet',str_repeat('a',64),0,20,new DateTimeImmutable('2026-10-06T10:31:00+00:00'))===true,'SQLite descriptor derivation cursor advances with compare-and-swap');
ok($derivations->advance('BITCOIN','BTC','mainnet',str_repeat('a',64),0,40,new DateTimeImmutable('2026-10-06T10:32:00+00:00'))===false,'SQLite descriptor derivation cursor rejects stale compare-and-swap');
$derivationReloaded=$derivations->state('BITCOIN','BTC','mainnet');
ok($derivationReloaded!==null && $derivationReloaded['next_index']===20,'SQLite descriptor derivation cursor persists exact next index');

$quoteStore=new SqliteQuoteStore($db->pdo);
$qNow=new DateTimeImmutable('2026-10-06T05:00:00+00:00');
$q=new Quote('quote_sql','TRON','USDT',6,'fp','USD','12.50','1','12500000','12500000',0,$qNow,$qNow->modify('+120 seconds'),[['provider'=>'a','rate'=>'1','observed_at'=>$qNow->format(DATE_ATOM)]],[]);
$quoteStore->save($q,'quote-idem','request-hash');
ok($quoteStore->findById('quote_sql')?->expectedAmountRaw()==='12500000','quote snapshot is durable');
ok($quoteStore->findByIdempotencyKey('quote-idem')['request_hash']==='request-hash','quote idempotency is durable');
ok($quoteStore->consume('quote_sql','pay_quote_sql',$qNow)==='consumed','quote consumption is durable and atomic');
ok($quoteStore->consume('quote_sql','pay_other',$qNow)==='already_consumed_other','quote cannot be consumed by a second payment');

$checkoutStore=new SqliteCheckoutSessionStore($db->pdo);
$cNow=new DateTimeImmutable('2026-10-06T05:00:00+00:00');
$session=new CheckoutSession('checkout_'.str_repeat('a',24),'abcdefghijklmnopqrstuvwxABCDEFGH','pay_sql','Store','Pay now',null,$cNow,$cNow->modify('+15 minutes'));
$checkoutStore->save($session,'checkout-idem','checkout-hash');
ok($checkoutStore->findById($session->id)?->paymentId==='pay_sql','checkout session snapshot is durable');
ok($checkoutStore->findByPublicToken($session->publicToken)?->id===$session->id,'checkout public token lookup is durable');
ok($checkoutStore->findByIdempotencyKey('checkout-idem')['request_hash']==='checkout-hash','checkout idempotency snapshot is durable');

// Transactional rollback: payment save and event publication are one critical transaction.
$rollbackService=new PaymentApplicationService($payments,$tx,$locks,$clock,new Boom(),new R());
$rolled=false;try{$rollbackService->create(new CreatePayment('pay_rollback','inv_rollback','order_rollback','TRON','USDT',6,'1000000','412222222222222222222222222222222222222222','USD','1.00'));}catch(RuntimeException){$rolled=true;}
ok($rolled && $payments->findById('pay_rollback')===null,'event failure rolls back payment write atomically');

echo "\n29 passed, 0 failed\n";
