# Current State — Imported V0.3.0

## What was imported

The repository baseline was imported from `spatial-flow-crypto-pay-trial-v0.3.0.zip` without rewriting the plugin's runtime identifiers.

The original archive SHA-256 is recorded in `IMPORT_MANIFEST.sha256`.

## Existing runtime modules

| Area | Current implementation |
|---|---|
| WooCommerce gateway | `spatial-flow-crypto-pay.php` |
| Database schema / activation | `spatial-flow-crypto-pay.php` |
| TRON network configuration | `spatial-flow-crypto-pay.php` |
| TRON / TRC20 verifier | `spatial-flow-crypto-pay.php` |
| Invoice service | `includes/class-sf-crypto-pay-invoice-service.php` |
| Payment / settlement service | `includes/class-sf-crypto-pay-payment-service.php` |
| REST controller | `includes/class-sf-crypto-pay-rest-controller.php` |
| Order guard | `includes/class-sf-crypto-pay-order-guard.php` |
| Order lock | `includes/class-sf-crypto-pay-order-lock.php` |
| Workspace auth token | `includes/class-sf-crypto-pay-workspace-token.php` |
| Response serializer | `includes/class-sf-crypto-pay-response.php` |
| Woo order-pay Workspace | `includes/class-sf-crypto-pay-workspace.php` |
| Legacy payment page | `templates/crypto-pay-page.php` |
| New Workspace template | `templates/crypto-order-pay-workspace.php` |

## Important V0.3.0 facts

- V0.3.0 adds the customer-facing Step-03 Crypto Workspace on top of the accepted V0.2.9 backend behavior.
- Automatic chain monitoring is not active; the customer submits a transaction hash.
- Invoice expiry is stored for schema/backward compatibility, but automatic expiration/countdown/replacement behavior is not active.
- `minimum_confirmations` is configurable but the current verifier primarily relies on confirmed TronGrid event semantics rather than a new independent confirmation worker.
- The code still contains the legacy `/crypto-pay/` route/AJAX path alongside the newer REST Workspace path.
- The payment core is not yet platform-neutral; the verifier and network configuration still depend on WordPress functions/settings.

## Baseline validation performed during import

- All PHP files passed `php -l` syntax checks in the extraction environment.
- No source file was removed from the imported plugin.
- The import deliberately keeps existing persistence keys and compatibility identifiers unchanged.

## Known architectural debt to resolve

1. TRON verification functions live in the main plugin bootstrap file.
2. Domain state, WooCommerce state, WordPress persistence, and chain-provider calls are interleaved.
3. Legacy AJAX and newer REST flows coexist.
4. Project-specific naming remains embedded in symbols, copy, assets, and settings.
5. The imported archive does not include an automated regression test suite.
6. Chain/provider abstraction does not yet exist.
