<?php
require_once dirname(__DIR__) . '/regression/bootstrap.php';

if (!class_exists('SF_Crypto_Pay_Core_Bridge')) {
    fwrite(STDERR, "FAIL  bundled plugin did not load Core bridge\n");
    exit(1);
}

if (!SF_Crypto_Pay_Core_Bridge::core_available()) {
    fwrite(STDERR, "FAIL  bundled plugin could not load vendored platform-neutral Core\n");
    exit(1);
}

echo "PASS  bundled WooCommerce plugin resolves vendored platform-neutral Core\n";
