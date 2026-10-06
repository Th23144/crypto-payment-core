<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
$files = array(
    'root' => $root . '/integrations/woocommerce/spatial-flow-crypto-pay/spatial-flow-crypto-pay.php',
    'payment' => $root . '/integrations/woocommerce/spatial-flow-crypto-pay/includes/class-sf-crypto-pay-payment-service.php',
    'invoice' => $root . '/integrations/woocommerce/spatial-flow-crypto-pay/includes/class-sf-crypto-pay-invoice-service.php',
    'bridge' => $root . '/integrations/woocommerce/spatial-flow-crypto-pay/includes/class-sf-crypto-pay-core-bridge.php',
);

foreach ($files as $name => $path) {
    if (!is_readable($path)) {
        fwrite(STDERR, "FAIL  missing source for architecture guard: {$name}\n");
        exit(1);
    }
    $files[$name] = (string) file_get_contents($path);
}

$forbidden = array(
    array('root', 'function sf_crypto_pay_verify_tron_usdt_payment_from_txinfo(', 'legacy transaction-info verifier implementation'),
    array('payment', 'settle_verified_payment(', 'legacy real-chain settlement engine'),
    array('payment', 'handle_verification_failure(', 'legacy verifier-result routing'),
    array('payment', 'persist_deterministic_failure(', 'legacy deterministic-failure persistence path'),
    array('bridge', 'SF_CRYPTO_PAY_FORCE_LEGACY_VERIFIER', 'legacy verifier force-switch'),
    array('bridge', 'self::$last_backend = \'legacy\'', 'legacy verifier backend'),
);

foreach ($forbidden as [$file, $needle, $label]) {
    if (strpos($files[$file], $needle) !== false) {
        fwrite(STDERR, "FAIL  Core-only Woo guard: {$label} was reintroduced.\n");
        exit(1);
    }
}

$required = array(
    array('root', 'Requires PHP: 8.1', 'Woo runtime floor'),
    array('root', 'SF_Crypto_Pay_Core_Bridge::verify_tron_usdt_payment(', 'compatibility verifier delegates to Core'),
    array('payment', 'SF_Crypto_Pay_Core_Application::submit_transaction(', 'real-chain settlement enters Core application service'),
    array('payment', 'settle_sandbox_payment(', 'Sandbox stays isolated from real-chain settlement'),
    array('invoice', 'return self::create_or_reuse_via_core($order);', 'invoice creation enters Core application service'),
);

foreach ($required as [$file, $needle, $label]) {
    if (strpos($files[$file], $needle) === false) {
        fwrite(STDERR, "FAIL  Core-only Woo guard: missing {$label}.\n");
        exit(1);
    }
}

echo "PASS  Woo real-chain runtime is Core-only; V0.3.0 compatibility is persistence/facade only.\n";
