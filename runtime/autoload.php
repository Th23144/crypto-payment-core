<?php
require_once dirname(__DIR__) . '/core/autoload.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'CryptoPaymentRuntime\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) return;
    $relative = substr($class, strlen($prefix));
    $path = __DIR__ . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($path)) require_once $path;
});
