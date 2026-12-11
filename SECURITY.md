# Security Policy

Crypto Payment Core is public development-stage payment-verification software, not a supported production payment service.

## Reporting

Do not open a public issue or pull request containing exploitable vulnerability details. Check the repository's [Security tab](https://github.com/Th23144/crypto-payment-core/security) for private vulnerability reporting. If the private-reporting option is enabled, use it. If it is unavailable, seek a private contact channel with the maintainer before sharing technical details. A dedicated security contact and response-time commitment have not yet been established.

## Sensitive data

Never submit private keys, seed phrases, production API credentials, customer personal data, live payment secrets, or unredacted production logs. Use synthetic fixtures and redact identifiers/credentials from reproductions.

## Supported versions and safe evaluation

No production-supported standalone release is declared. Use isolated disposable environments with synthetic fixtures only. Do not promote draft branches, enable experimental automatic settlement, or connect real merchant funds without independent review and completion of the release gates. See [Project status](PROJECT_STATUS.md) and [the open integration gate](https://github.com/Th23144/crypto-payment-core/issues/20).

Delivery through HTTP webhooks is at-least-once. Integrators must authenticate signatures and handle repeated event IDs idempotently. The preview includes fenced worker leases and stale-owner protection. It does not guarantee exactly-once HTTP delivery; receivers must deduplicate, including recovery after a crash or lost acknowledgement.
