#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
WP_ROOT="$(mktemp -d)"
WP_CLI="$(mktemp)"
trap 'rm -rf "$WP_ROOT"; rm -f "$WP_CLI"' EXIT

export CPC_WP_ROOT="$WP_ROOT"
: "$CPC_DB_HOST"
: "$CPC_DB_NAME"
: "$CPC_DB_USER"
: "$CPC_DB_PASSWORD"

curl -fsSL --retry 3 https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar -o "$WP_CLI"
php "$WP_CLI" --info >/dev/null
wp() { php "$WP_CLI" "$@" --path="$WP_ROOT" --quiet; }

echo "Provisioning pinned WordPress 6.9.4 on real database at $CPC_DB_HOST..."
wp core download --version=6.9.4
wp config create --dbname="$CPC_DB_NAME" --dbuser="$CPC_DB_USER" \
    --dbpass="$CPC_DB_PASSWORD" --dbhost="$CPC_DB_HOST" --skip-check
wp core install --url="http://cpc-concurrency.test" \
    --title="CPC isolated real database test" --admin_user="cpc_ci" \
    --admin_password="ci-not-a-real-merchant-secret" \
    --admin_email="ci@example.test" --skip-email

# Provision the pinned Woo archive explicitly; never infer plugin activation
# from WP-CLI's quiet install output. Invoke WordPress's real activation API.
curl -fsSL --retry 3 https://downloads.wordpress.org/plugin/woocommerce.10.4.3.zip -o "$WP_ROOT/cpc-ci-woocommerce.zip"
unzip -tqq "$WP_ROOT/cpc-ci-woocommerce.zip"
unzip -q "$WP_ROOT/cpc-ci-woocommerce.zip" -d "$WP_ROOT/wp-content/plugins"
rm -f "$WP_ROOT/cpc-ci-woocommerce.zip"
activate_checked() {
  php -r '
    require getenv("CPC_WP_ROOT")."/wp-load.php";
    require_once ABSPATH."wp-admin/includes/plugin.php";
    $plugin=$argv[1];
    if (!is_file(WP_PLUGIN_DIR."/".$plugin)) {
      fwrite(STDERR,"Missing expected plugin entrypoint: ".$plugin.PHP_EOL); exit(1);
    }
    $result=activate_plugin($plugin);
    if (is_wp_error($result)) {
      fwrite(STDERR,"WordPress activation failed: ".$result->get_error_code().": ".$result->get_error_message().PHP_EOL); exit(1);
    }
    if (!is_plugin_active($plugin)) {
      fwrite(STDERR,"Plugin did not become active: ".$plugin.PHP_EOL); exit(1);
    }
    echo "ACTIVATION_OK ".$plugin.PHP_EOL;
  ' "$1"
}
activate_checked woocommerce/woocommerce.php
# Refuse to test an unverified reconstructed or truncated historical ZIP.
(
  cd "$ROOT/tests/fixtures/legacy"
  sha256sum -c "$ROOT/BASELINE_SOURCE.sha256"
)
# Install the byte-verified historical fixture under its exact plugin slug.
# Do not rely on ZIP-name inference or an install command's implicit activation.
unzip -tqq "$ROOT/tests/fixtures/legacy/spatial-flow-crypto-pay-trial-v0.3.0.zip"
unzip -q "$ROOT/tests/fixtures/legacy/spatial-flow-crypto-pay-trial-v0.3.0.zip" -d "$WP_ROOT/wp-content/plugins"
(
  cd "$WP_ROOT/wp-content/plugins/spatial-flow-crypto-pay"
  sha256sum -c "$ROOT/BASELINE_V0.3.0_FILES.sha256"
  test "$(find . -type f | wc -l | tr -d ' ')" = 15
)
activate_checked spatial-flow-crypto-pay/spatial-flow-crypto-pay.php
php -r '
  require getenv("CPC_WP_ROOT")."/wp-load.php";
  if (!class_exists("WooCommerce") || !class_exists("SF_Crypto_Pay_Order_Lock")) {
    fwrite(STDERR,"Fresh WordPress bootstrap did not load both expected plugin classes".PHP_EOL); exit(1);
  }
  echo "LEGACY_BOOTSTRAP_OK".PHP_EOL;
'

echo "Testing unmodified V0.3.0 MySQL/MariaDB advisory locks..."
CPC_WP_ROOT="$WP_ROOT" python3 "$ROOT/tests/mysql/validate-concurrency.py" legacy

echo "Upgrading plugin files in-place WITHOUT resetting database..."
bash "$ROOT/tools/build-woocommerce-plugin.sh" >/dev/null
# Overlay the pinned new build at the same path, preserving the database
# and plugin activation identity, as in the separate real-upgrade harness.
unzip -oq "$ROOT/dist/spatial-flow-crypto-pay-core-migration-dev.zip" -d "$WP_ROOT/wp-content/plugins"
test -f "$WP_ROOT/wp-content/plugins/spatial-flow-crypto-pay/vendor/crypto-payment-core/autoload.php"
php -r '
  require getenv("CPC_WP_ROOT")."/wp-load.php";
  require_once ABSPATH."wp-admin/includes/plugin.php";
  if (!is_plugin_active("spatial-flow-crypto-pay/spatial-flow-crypto-pay.php") ||
      !class_exists("WooCommerce") || !class_exists("SF_Crypto_Pay_Order_Lock") ||
      !class_exists("SF_Crypto_Pay_Core_Application")) {
    fwrite(STDERR,"Fresh Core replacement bootstrap/activation failed".PHP_EOL); exit(1);
  }
  echo "CORE_BOOTSTRAP_OK".PHP_EOL;
'

echo "Testing current Woo/Core adapter on real database with independent PHP processes..."
CPC_WP_ROOT="$WP_ROOT" python3 "$ROOT/tests/mysql/validate-concurrency.py" current

# Smoke the NO-FUNDS prepare stage of real merchant-funded acceptance using a
# dedicated CI staging site and dummy public address. No blockchain transfer is
# constructed/signed; the invoice must remain awaiting payment.
wp config set WP_ENVIRONMENT_TYPE staging --type=constant
prepared="$(CPC_WP_ROOT="$WP_ROOT" CPC_LIVE_TEST_ACK=ISOLATED_STAGING_ONLY \
  CPC_TRON_RECEIVER=412222222222222222222222222222222222222222 \
  CPC_TRON_AMOUNT_USDT=1.00 php "$ROOT/tests/live/woo-tron-payment.php" prepare)"
printf '%s\n' "$prepared"
printf '%s\n' "$prepared" | grep -q '"stage":"prepared_real_invoice_before_transfer"'
printf '%s\n' "$prepared" | grep -q '"funds_sent_by_script":false'
echo "CPC_TRON_STAGING_PREPARE_GATE=PASS"
echo "CPC_MYSQL_CONCURRENCY_GATE=PASS"
