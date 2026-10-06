# Reproducible WooCommerce development artifact

The WooCommerce adapter development package is built by
`tools/build-woocommerce-plugin.sh`.

## Output

A successful build writes:

- `spatial-flow-crypto-pay-core-migration-dev.zip`
- `spatial-flow-crypto-pay-core-migration-dev.sha256`
- `spatial-flow-crypto-pay-core-migration-dev.provenance.json`

The ZIP also contains `spatial-flow-crypto-pay/BUILD-PROVENANCE.json`.

## Reproducibility contract

The build uses the source commit timestamp as `SOURCE_DATE_EPOCH` unless the
caller already supplies that standard environment variable. ZIP entries are
sorted, timestamps are normalized, file permissions are deterministic, and ZIP
compression settings are fixed.

The provenance record contains only deterministic source facts:

- artifact format version
- component/plugin identity
- plugin runtime version
- source commit SHA
- source tree SHA
- source date epoch

It deliberately does not include the wall-clock build time, hostname, runner
name, absolute checkout path, or other per-build values.

The build refuses to package dirty changes under `core/` or the Woo integration
source directory unless `CPC_ALLOW_DIRTY_BUILD=1` is explicitly set. That
override is for local experimentation and must not be used for release
provenance.

## CI gate

`tests/build/reproducible-woocommerce-artifact.sh` builds the package twice into
separate directories and requires identical SHA-256 digests. It also verifies:

- archive paths are unique and lexically ordered
- the expected top-level plugin directory is present
- embedded provenance matches the checked-out Git commit/tree
- `source_date_epoch` matches the source commit timestamp
- all ZIP entries share the normalized timestamp
- the external SHA-256 sidecar matches the ZIP bytes

GitHub Actions uploads the verified ZIP, checksum, and provenance JSON as one
development artifact tied to the source commit.

This gate proves deterministic packaging for the checked-out source. It does not
by itself make the plugin production-ready or replace signature/release-key
policy, live-network validation, upgrade testing, or the remaining security
review.
