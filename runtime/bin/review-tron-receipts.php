<?php
/**
 * One-shot, opt-in independent verification review of previously observed
 * candidate transfers. No settlement, payment mutation, wallet write or cron.
 *
 * CPC_WATCH_ONLY_ACK=OBSERVE_ONLY php runtime/bin/review-tron-receipts.php
 */
require_once dirname(__DIR__).'/autoload.php';

use CryptoPaymentCore\Tron\AddressCodec;
use CryptoPaymentCore\Tron\TronGridUsdtVerifier;
use CryptoPaymentCore\Tron\TronNetworkConfig;
use CryptoPaymentRuntime\Asset\ConfiguredAssetRegistry;
use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Database\SqliteDatabase;
use CryptoPaymentRuntime\Discovery\SqliteIncomingTransferCorrelator;
use CryptoPaymentRuntime\Discovery\WatchReceiptReviewService;
use CryptoPaymentRuntime\Http\StreamHttpClient;

try {
    if(PHP_SAPI!=='cli'||getenv('CPC_WATCH_ONLY_ACK')!=='OBSERVE_ONLY') {
        throw new RuntimeException('Explicit OBSERVE_ONLY acknowledgement required.');
    }
    $config=RuntimeConfig::fromEnvironment(dirname(__DIR__,2));
    $config->assertSafe();
    if($config->tronApiBase!=='https://api.trongrid.io'
       ||AddressCodec::normalizeToHex($config->tronUsdtContract)!==
         '41a614f803b6fd780986a42c78ec9c7f77e6ded13c') {
        throw new RuntimeException('This standalone review worker only supports vetted TRON mainnet USDT.');
    }
    $limit=(string)(getenv('CPC_WATCH_REVIEW_LIMIT')?:'10');
    if(!ctype_digit($limit)||(int)$limit<1||(int)$limit>100) {
        throw new RuntimeException('Invalid CPC_WATCH_REVIEW_LIMIT.');
    }
    $db=new SqliteDatabase($config->databasePath);
    $db->migrate();
    $http=new StreamHttpClient();
    $assetRegistry=new ConfiguredAssetRegistry($config);
    $verifier=new TronGridUsdtVerifier(
        $http,new TronNetworkConfig($config->tronApiBase,$config->tronUsdtContract,$config->tronApiKey)
    );
    $service=new WatchReceiptReviewService(
        $db->pdo,new SqliteIncomingTransferCorrelator($db->pdo,$assetRegistry),$verifier
    );
    $stats=$service->run(new DateTimeImmutable('now',new DateTimeZone('UTC')),(int)$limit);
    echo json_encode(array(
        'mode'=>'REVIEW_ONLY',
        'stats'=>$stats,
        'receipt_uniqueness_fully_proven'=>false,
        'automatic_settlement'=>false,
        'payment_writes'=>false,
        'wallet_writes'=>false
    ),JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),"\n";
} catch(Throwable $e) {
    fwrite(STDERR,"Independent receipt review failed closed. Check local configuration and diagnostics.\n");
    exit(2);
}
