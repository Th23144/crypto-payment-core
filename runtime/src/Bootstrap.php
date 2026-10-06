<?php
namespace CryptoPaymentRuntime;

use CryptoPaymentCore\Application\PaymentApplicationService;
use CryptoPaymentRuntime\Api\Application;
use CryptoPaymentRuntime\Asset\ConfiguredAssetRegistry;
use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Database\SqliteDatabase;
use CryptoPaymentRuntime\Event\SqliteOutboxPublisher;
use CryptoPaymentRuntime\Http\StreamHttpClient;
use CryptoPaymentRuntime\Lock\SqliteTransactionalLockManager;
use CryptoPaymentRuntime\Repository\SqliteIdempotencyStore;
use CryptoPaymentRuntime\Repository\SqlitePaymentRepository;
use CryptoPaymentRuntime\Repository\SqliteTransactionRepository;
use CryptoPaymentRuntime\ReceivingAddress\SqliteReceivingAddressStore;
use CryptoPaymentRuntime\Quote\SqliteQuoteStore;
use CryptoPaymentRuntime\Rate\ConfiguredRateProviderFactory;
use CryptoPaymentRuntime\Checkout\SqliteCheckoutSessionStore;
use CryptoPaymentCore\PaymentRequest\PaymentRequestBuilder;
use CryptoPaymentRuntime\Support\SystemClock;
use CryptoPaymentRuntime\Verifier\ConfiguredVerifierRegistry;

final class Bootstrap {
    public static function application(?RuntimeConfig $config=null): Application {
        $config ??= RuntimeConfig::fromEnvironment(dirname(__DIR__, 2));
        $config->assertSafe();
        $db=new SqliteDatabase($config->databasePath); $db->migrate();
        $payments=new SqlitePaymentRepository($db->pdo);
        $transactions=new SqliteTransactionRepository($db->pdo);
        $locks=new SqliteTransactionalLockManager($config->lockDirectory,$db->pdo);
        $clock=new SystemClock();
        $events=new SqliteOutboxPublisher($db->pdo);
        $assets=new ConfiguredAssetRegistry($config);
        $verifiers=new ConfiguredVerifierRegistry(new StreamHttpClient(),$config);
        $service=new PaymentApplicationService($payments,$transactions,$locks,$clock,$events,$verifiers,$assets);
        $receivingAddresses=new SqliteReceivingAddressStore($db->pdo);
        $quoteStore=new SqliteQuoteStore($db->pdo);
        $quoteEngine=ConfiguredRateProviderFactory::engine($config,new StreamHttpClient());
        $checkoutSessions=new SqliteCheckoutSessionStore($db->pdo);
        return new Application(
            $config,$service,$payments,new SqliteIdempotencyStore($db->pdo),$locks,$clock,
            $assets,$receivingAddresses,$quoteEngine,$quoteStore,new PaymentRequestBuilder(),$checkoutSessions,$events
        );
    }
}
