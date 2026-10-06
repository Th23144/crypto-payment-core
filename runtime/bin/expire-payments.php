<?php
require_once dirname(__DIR__) . '/autoload.php';

use CryptoPaymentCore\Application\PaymentApplicationService;
use CryptoPaymentRuntime\Asset\ConfiguredAssetRegistry;
use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Database\SqliteDatabase;
use CryptoPaymentRuntime\Event\SqliteOutboxPublisher;
use CryptoPaymentRuntime\Http\StreamHttpClient;
use CryptoPaymentRuntime\Lifecycle\ExpirySweeper;
use CryptoPaymentRuntime\Lock\SqliteTransactionalLockManager;
use CryptoPaymentRuntime\Repository\SqlitePaymentRepository;
use CryptoPaymentRuntime\Repository\SqliteTransactionRepository;
use CryptoPaymentRuntime\Support\SystemClock;
use CryptoPaymentRuntime\Verifier\ConfiguredVerifierRegistry;

$config=RuntimeConfig::fromEnvironment(dirname(__DIR__,2));
$config->assertSafe();
$db=new SqliteDatabase($config->databasePath);$db->migrate();
$payments=new SqlitePaymentRepository($db->pdo);
$transactions=new SqliteTransactionRepository($db->pdo);
$locks=new SqliteTransactionalLockManager($config->lockDirectory,$db->pdo);
$clock=new SystemClock();
$events=new SqliteOutboxPublisher($db->pdo);
$assets=new ConfiguredAssetRegistry($config);
$verifiers=new ConfiguredVerifierRegistry(new StreamHttpClient(),$config);
$service=new PaymentApplicationService($payments,$transactions,$locks,$clock,$events,$verifiers,$assets);

$stats=(new ExpirySweeper($db->pdo,$service,$clock))->run((int)($argv[1]??500));
echo json_encode($stats,JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT)."\n";
