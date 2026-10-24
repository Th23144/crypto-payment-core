<?php
/**
 * Opt-in, one-shot watch-only poller for cron/systemd timer integration.
 * Safe by default: requires explicit consent and a real configured SQLite DB,
 * never signs or sends funds and never changes payment or order status.
 *
 * Run only on a disposable environment until CI and provider acceptance pass:
 * CPC_WATCH_ONLY_ACK=OBSERVE_ONLY php runtime/bin/poll-tron-incoming.php
 */
require_once dirname(__DIR__) . '/autoload.php';

use CryptoPaymentCore\Tron\AddressCodec;
use CryptoPaymentCore\Tron\TronGridIncomingTransferDiscovery;
use CryptoPaymentCore\Tron\TronNetworkConfig;
use CryptoPaymentRuntime\Asset\ConfiguredAssetRegistry;
use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Database\SqliteDatabase;
use CryptoPaymentRuntime\Discovery\SqliteIncomingTransferCorrelator;
use CryptoPaymentRuntime\Discovery\SqliteWatchStore;
use CryptoPaymentRuntime\Discovery\WatchOnlyPollingService;
use CryptoPaymentRuntime\Http\StreamHttpClient;

try {
    if (PHP_SAPI!=='cli' || getenv('CPC_WATCH_ONLY_ACK')!=='OBSERVE_ONLY') {
        throw new RuntimeException('CPC_WATCH_ONLY_ACK=OBSERVE_ONLY is required.');
    }
    $config=RuntimeConfig::fromEnvironment(dirname(__DIR__,2));
    $config->assertSafe();
    if ($config->tronApiBase!=='https://api.trongrid.io'
        || AddressCodec::normalizeToHex($config->tronUsdtContract)!==
           '41a614f803b6fd780986a42c78ec9c7f77e6ded13c') {
        throw new RuntimeException('Automatic observer only supports vetted TRON mainnet provider/USDT identity.');
    }

    $targets=(string)(getenv('CPC_WATCH_TARGET_LIMIT')?:'10');
    $pages=(string)(getenv('CPC_WATCH_PAGE_LIMIT')?:'3');
    if (!ctype_digit($targets)||!ctype_digit($pages)
        || (int)$targets<1 || (int)$targets>100
        || (int)$pages<1 || (int)$pages>20) {
        throw new RuntimeException('Invalid CPC_WATCH_TARGET_LIMIT/CPC_WATCH_PAGE_LIMIT bounds.');
    }

    $db=new SqliteDatabase($config->databasePath);
    $db->migrate(); // Additive, watch-only tables only for this release slice.
    $assets=new ConfiguredAssetRegistry($config);
    $tron=new TronNetworkConfig($config->tronApiBase,$config->tronUsdtContract,$config->tronApiKey);
    $poller=new WatchOnlyPollingService(
        new SqliteWatchStore($db->pdo),
        new SqliteIncomingTransferCorrelator($db->pdo,$assets),
        new TronGridIncomingTransferDiscovery(new StreamHttpClient(),$tron,'TRON'),
        $tron
    );
    $stats=$poller->run(new DateTimeImmutable('now',new DateTimeZone('UTC')),(int)$targets,(int)$pages);
    echo json_encode(array(
        'mode'=>'OBSERVE_ONLY',
        'network'=>'TRON_MAINNET',
        'stats'=>$stats,
        'payment_writes'=>false,
        'settlement_executed'=>false,
        'wallet_writes'=>false
    ),JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),"\n";
    // Provider/storage anomalies must propagate as nonzero exit for schedulers.
    if ($stats['errors']>0)exit(3);
} catch (Throwable $e) {
    // Never print provider bearer keys or sensitive database contents.
    fwrite(STDERR,"Watch-only TRON poller failed closed; see local configuration and logs.\n");
    exit(2);
}
