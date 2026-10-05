<?php
require_once dirname(__DIR__) . '/autoload.php';
use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Database\SqliteDatabase;
$config=RuntimeConfig::fromEnvironment(dirname(__DIR__,2));
$db=new SqliteDatabase($config->databasePath); $db->migrate();
echo "Database schema is current: {$config->databasePath}\n";
