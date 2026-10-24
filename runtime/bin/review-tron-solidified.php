<?php
/**
 * Separate opt-in solidified-state receipt review; does not settle payments.
 * CPC_WATCH_ONLY_ACK=OBSERVE_ONLY php runtime/bin/review-tron-solidified.php
 */
require_once dirname(__DIR__).'/autoload.php';

use CryptoPaymentCore\Tron\AddressCodec;
use CryptoPaymentCore\Tron\TronNetworkConfig;
use CryptoPaymentCore\Tron\TronSolidifiedReceiptInspector;
use CryptoPaymentRuntime\Asset\ConfiguredAssetRegistry;
use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Database\SqliteDatabase;
use CryptoPaymentRuntime\Discovery\SqliteIncomingTransferCorrelator;
use CryptoPaymentRuntime\Discovery\WatchSolidifiedReviewService;
use CryptoPaymentRuntime\Http\StreamHttpClient;

try {
    if(PHP_SAPI!=='cli'||getenv('CPC_WATCH_ONLY_ACK')!=='OBSERVE_ONLY') {
        throw new RuntimeException('OBSERVE_ONLY acknowledgement required.');
    }
    $config=RuntimeConfig::fromEnvironment(dirname(__DIR__,2));
    $config->assertSafe();
    if($config->tronApiBase!=='https://api.trongrid.io'
       ||AddressCodec::normalizeToHex($config->tronUsdtContract)!==
         '41a614f803b6fd780986a42c78ec9c7f77e6ded13c') {
        throw new RuntimeException('Only vetted mainnet TRON USDT is supported in this observer.');
    }
    $limit=(string)(getenv('CPC_WATCH_SOLIDIFIED_LIMIT')?:'10');
    if(!ctype_digit($limit)||(int)$limit<1||(int)$limit>100) {
        throw new RuntimeException('Invalid CPC_WATCH_SOLIDIFIED_LIMIT.');
    }
    $db=new SqliteDatabase($config->databasePath);
    $db->migrate();
    $assets=new ConfiguredAssetRegistry($config);
    $source=new TronSolidifiedReceiptInspector(
        new StreamHttpClient(),new TronNetworkConfig($config->tronApiBase,$config->tronUsdtContract,$config->tronApiKey)
    );
    $service=new WatchSolidifiedReviewService(
        $db->pdo,new SqliteIncomingTransferCorrelator($db->pdo,$assets),$source
    );
    $stats=$service->run(new DateTimeImmutable('now',new DateTimeZone('UTC')),(int)$limit);
    echo json_encode(array(
        'mode'=>'SOLIDIFIED_RECEIPT_REVIEW_ONLY',
        'stats'=>$stats,
        'automatic_settlement'=>false,
        'payment_writes'=>false,
        'wallet_writes'=>false
    ),JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),"\n";
} catch(Throwable $e) {
    fwrite(STDERR,"Solidified receipt reviewer failed closed. Check local configuration.\n");
    exit(2);
}
