#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

printf '%s\n' '== PHP syntax: imported WooCommerce integration =='
while IFS= read -r -d '' file; do
  php -l "$file" >/dev/null
done < <(find integrations/woocommerce -type f -name '*.php' -print0)

printf '%s\n' '== PHP syntax: platform-neutral core =='
while IFS= read -r -d '' file; do
  php -l "$file" >/dev/null
done < <(find core -type f -name '*.php' -print0)

printf '%s\n' '== PHP syntax: test harness =='
while IFS= read -r -d '' file; do
  php -l "$file" >/dev/null
done < <(find tests -type f -name '*.php' -print0)

printf '%s\n' '== PHP syntax: headless runtime and watch-only payment stack =='
while IFS= read -r -d '' file; do
  php -l "$file" >/dev/null
done < <(find runtime -type f -name '*.php' -print0)

printf '%s\n' '== Woo compatibility facade regression =='
php tests/regression/run.php

printf '%s\n' '== Payment service / guard regression =='
php tests/service/run.php

printf '%s\n' '== WooCommerce/Core domain mapping =='
php tests/service/domain-mapper.php

printf '%s\n' '== WooCommerce/Core application adapter =='
php tests/service/core-application.php

printf '%s\n' '== Order-lock regression =='
php tests/service/order-lock.php

printf '%s\n' '== Settlement regression =='
php tests/settlement/run.php

printf '%s\n' '== Platform-neutral Core =='
php tests/core/run.php

printf '%s\n' '== Woo facade/Core conformance =='
php tests/conformance/run.php

printf '%s\n' '== Platform-neutral payment domain =='
php tests/domain/run.php

printf '%s\n' '== Watch-only incoming transfer discovery (TRON mock-provider) =='
php tests/discovery/run.php

printf '%s\n' '== EVM multi-chain foundation =='
php tests/evm/run.php

printf '%s\n' '== Reviewed EVM chain/token presets =='
php tests/evm/presets.php

printf '%s\n' '== Solana multi-chain foundation =='
php tests/solana/run.php

printf '%s\n' '== Bitcoin UTXO family =='
php tests/bitcoin/run.php

printf '%s\n' '== Bitcoin watch-only descriptor derivation =='
php tests/bitcoin/descriptor-derivation.php

printf '%s\n' '== Quote / exchange-rate engine =='
php tests/quote/run.php

printf '%s\n' '== First-party market-data provider adapters =='
php tests/quote/provider-adapters.php

printf '%s\n' '== Payment request URI standards =='
php tests/payment-request/run.php

printf '%s\n' '== Wallet deep-link compatibility fixtures =='
php tests/payment-request/wallet-compatibility.php

printf '%s\n' '== Browser checkout JavaScript / local QR =='
if command -v node >/dev/null 2>&1; then
  node --check runtime/public/assets/checkout.js
  node runtime/tests/qr-smoke.js
  node runtime/tests/browser-wallet-smoke.js
else
  printf '%s\n' 'SKIP browser checkout JavaScript tests (node unavailable)'
fi

printf '%s\n' '== Headless runtime API =='
php runtime/tests/run.php

printf '%s\n' '== Headless security hardening =='
php runtime/tests/security.php

printf '%s\n' '== Headless real-network contracts =='
php runtime/tests/network.php

printf '%s\n' '== Real SQLite Webhook lease / concurrent Worker regression =='
php runtime/tests/webhook-lease-concurrency.php

printf '%s\n' '== Webhook migration and stale retry snapshot boundaries =='
php runtime/tests/webhook-lease-boundaries.php

printf '%s\n' '== SQLite engine/schema shadow verification =='
python3 runtime/tests/sqlite_schema.py

printf '%s\n' '== Required pdo_sqlite extension for real payment persistence acceptance =='
php -r 'if (!extension_loaded("pdo_sqlite")) {fwrite(STDERR, "FAIL: pdo_sqlite is required; SQLite payment acceptance tests cannot be skipped.\n"); exit(1);}'

printf '%s\n' '== Legacy SQLite address migration failure rollback and recovery =='
php runtime/tests/sqlite-legacy-migration-rollback.php

printf '%s\n' '== Cross-process WAL lock, duplicate claim, nested call and rollback =='
php runtime/tests/sqlite-scoped-lock-concurrency.php

printf '%s\n' '== Headless SQLite persistence =='
php runtime/tests/sqlite.php

printf '%s\n' '== Read-only incoming transfer invoice correlation =='
php runtime/tests/correlation.php

printf '%s\n' '== Watch-only transfer polling / persisted checkpoint (SQLite) =='
php runtime/tests/watch-polling.php

printf '%s\n' '== Independent receipt verification and locked invoice recheck =='
php runtime/tests/receipt-review.php

printf '%s\n' '== Complete solidified TRON receipt and event uniqueness =='
php tests/solidified/run.php

printf '%s\n' '== Locked durable solidified receipt review (SQLite) =='
php runtime/tests/solidified-review.php

printf '%s\n' '== Locked Core automatic settlement preflight (non-authorizing SQLite audit) =='
php runtime/tests/auto-settlement-preflight.php

printf '%s\n' '== Experimental atomic Core payment settlement and transaction rollback (SQLite) =='
php runtime/tests/atomic-auto-settlement.php

printf '%s\n' '== Core-only Woo architecture guard =='
php tests/build/core-only-woo.php

printf '%s\n' '== Build standalone WooCommerce integration =='
./tools/build-woocommerce-plugin.sh >/dev/null
SF_TEST_PLUGIN_PATH="$ROOT/dist/spatial-flow-crypto-pay/spatial-flow-crypto-pay.php" php tests/build/bundled-core.php

printf '%s\n' '== Build real WordPress/WooCommerce Playground acceptance bundle =='
./tools/build-wordpress-acceptance-bundle.sh >/dev/null
php -l tests/wordpress/m5-acceptance.php >/dev/null

printf '%s\n' 'ALL TEST SUITES PASSED'
