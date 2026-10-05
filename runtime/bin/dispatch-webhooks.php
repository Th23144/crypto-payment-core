<?php
require_once dirname(__DIR__) . '/autoload.php';
use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Database\SqliteDatabase;
use CryptoPaymentRuntime\Webhook\WebhookDispatcher;
$config=RuntimeConfig::fromEnvironment(dirname(__DIR__,2)); $config->assertSafe();
$db=new SqliteDatabase($config->databasePath); $db->migrate();
$stats=(new WebhookDispatcher($db->pdo,$config))->run((int)($argv[1] ?? 50));
echo json_encode($stats,JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT)."\n";
