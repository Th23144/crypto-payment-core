#!/usr/bin/env bash
# Persistent, isolated TRON acceptance. No public ingress, never production WP.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ENV_FILE="$ROOT/deploy/tron-staging/.env.local"
COMPOSE="$ROOT/deploy/tron-staging/compose.yaml"
action="${1:-}"

die() { echo "ERROR: $*" >&2; exit 1; }
need() { command -v "$1" >/dev/null || die "Missing required command: $1"; }
dc() { docker compose --env-file "$ENV_FILE" -f "$COMPOSE" "$@"; }
wp() { dc exec -T wordpress wp --allow-root --path=/var/www/html "$@"; }
ready() {
  [[ -s "$ENV_FILE" ]] || die "Run 'bash tools/tron-staging.sh init' first."
  dc exec -T wordpress test -r /var/www/html/wp-load.php ||
    die "Dedicated staging WordPress container is not running."
  [[ "$(wp eval 'echo wp_get_environment_type();' --skip-themes)" == staging ]] ||
    die "Refusing non-staging WordPress environment."
}
case "$action" in
  init)
    for cmd in docker openssl php python3 git; do need "$cmd"; done
    docker compose version >/dev/null || die "Docker Compose v2 required."
    if [[ ! -f "$ENV_FILE" ]]; then
      umask 077
      {
        printf 'CPC_STAGING_DB_PASSWORD=%s\n' "$(openssl rand -hex 24)"
        printf 'CPC_STAGING_DB_ROOT_PASSWORD=%s\n' "$(openssl rand -hex 24)"
        printf 'CPC_STAGING_WP_ADMIN_PASSWORD=%s\n' "$(openssl rand -hex 24)"
      } > "$ENV_FILE"
      chmod 600 "$ENV_FILE"
      echo "Private staging credentials created. Never commit deploy/tron-staging/.env.local."
    fi
    # Generated locally as KEY=hex; no user-supplied shell syntax required.
    # shellcheck disable=SC1090
    source "$ENV_FILE"
    [[ -n "${CPC_STAGING_DB_PASSWORD:-}" && -n "${CPC_STAGING_WP_ADMIN_PASSWORD:-}" ]] ||
      die "Invalid staging credential file."
    dc up -d --build
    for i in $(seq 1 40); do
      if dc exec -T wordpress test -r /var/www/html/wp-load.php >/dev/null 2>&1; then break; fi
      sleep 2
    done
    dc exec -T wordpress test -r /var/www/html/wp-load.php ||
      die "WordPress did not initialize its persistent file volume."
    if ! wp core is-installed --skip-plugins --skip-themes >/dev/null 2>&1; then
      wp core install --skip-email \
        --url=http://cpc-tron-staging.invalid \
        --title="Crypto Payment isolated TRON staging" \
        --admin_user=cpc_staging_operator \
        --admin_password="$CPC_STAGING_WP_ADMIN_PASSWORD" \
        --admin_email=operator@example.invalid
      wp option update timezone_string UTC
      wp option update woocommerce_currency USD
    fi
    if ! wp plugin is-installed woocommerce >/dev/null 2>&1; then
      wp plugin install "https://downloads.wordpress.org/plugin/woocommerce.10.4.3.zip" --activate
    else
      wp plugin activate woocommerce
    fi
    if ! wp plugin is-installed spatial-flow-crypto-pay >/dev/null 2>&1; then
      bash "$ROOT/tools/build-woocommerce-plugin.sh" >/dev/null
      file="$ROOT/dist/spatial-flow-crypto-pay-core-migration-dev.zip"
      [[ -s "$file" ]] || die "Current Woo Core plugin ZIP missing."
      dc cp "$file" wordpress:/tmp/cpc-staging-woo.zip
      wp plugin install /tmp/cpc-staging-woo.zip --activate
      dc exec -T wordpress rm -f /tmp/cpc-staging-woo.zip
    else
      wp plugin activate spatial-flow-crypto-pay
    fi
    ready
    wp eval '
      if(!class_exists("SF_Crypto_Pay_Core_Application") ||
         !SF_Crypto_Pay_Core_Application::available() ||
         get_option("timezone_string")!=="UTC") {
        throw new RuntimeException("Core Woo plugin or UTC timezone not ready.");
      }
      echo "CPC_STAGING_READY=PASS\n";
    '
    echo "No money sent. Persisted DB and WP volumes have no host-published ports."
    echo "Next: bash tools/tron-staging.sh prepare TRON_PUBLIC_RECEIVER 1.00"
    ;;
  prepare)
    [[ $# -eq 2 || $# -eq 3 ]] || die "Usage: bash tools/tron-staging.sh prepare TRON_PUBLIC_RECEIVER [1.00]"
    ready
    address="$2"; amount="${3:-1.00}"
    [[ "$address" =~ ^T[1-9A-HJ-NP-Za-km-z]{33}$ ]] || die "Expected PUBLIC TRON T... address (Core verifies checksum)."
    [[ "$amount" =~ ^(0|[1-5])(\.[0-9]{1,2})?$ ]] || die "Allowed test amount: 0.01 to 5.00 USDT."
    dc exec -T -e CPC_LIVE_TEST_ACK=ISOLATED_STAGING_ONLY \
      -e CPC_WP_ROOT=/var/www/html \
      -e "CPC_TRON_RECEIVER=$address" -e "CPC_TRON_AMOUNT_USDT=$amount" \
      wordpress php /cpc-repository/tests/live/woo-tron-payment.php prepare
    ;;
  preflight)
    [[ $# -eq 1 ]] || die "Usage: bash tools/tron-staging.sh preflight"
    ready
    dc exec -T -e CPC_LIVE_TEST_ACK=ISOLATED_STAGING_ONLY \
      -e CPC_WP_ROOT=/var/www/html \
      wordpress php /cpc-repository/tests/live/woo-tron-payment.php preflight
    ;;
  settle)
    [[ $# -eq 2 ]] || die "Usage: bash tools/tron-staging.sh settle 64_HEX_TRON_HASH"
    ready
    [[ "$2" =~ ^[a-fA-F0-9]{64}$ ]] || die "Expected public 64-hex TRON transaction hash."
    dc exec -T -e CPC_LIVE_TEST_ACK=ISOLATED_STAGING_ONLY \
      -e CPC_WP_ROOT=/var/www/html -e "CPC_TRON_TX_HASH=$2" \
      wordpress php /cpc-repository/tests/live/woo-tron-payment.php settle
    ;;
  status)
    ready
    wp eval '
      $r=get_option("cpc_live_tron_acceptance_v1",false);
      if(!is_array($r)){echo "CPC_STAGING_STATUS=no_invoice\n";return;}
      $id=(int)($r["order_id"]??0);
      $order=wc_get_order($id);
      $invoice=SF_Crypto_Pay_Invoice_Service::get_invoice((string)($r["invoice_id"]??""),$id);
      echo "CPC_STAGING_STATUS=".wp_json_encode([
        "order_id"=>$id, "invoice_id"=>(string)($r["invoice_id"]??""),
        "stage"=>(string)($r["stage"]??""),
        "created_at_utc"=>(string)($r["created_at_utc"]??""),
        "invoice_status"=>is_object($invoice)?$invoice->status:"missing",
        "woo_paid"=>$order instanceof WC_Order?$order->is_paid():false,
      ])."\n";
    '
    ;;
  stop)
    [[ -f "$ENV_FILE" ]] || die "Staging was never initialized."
    dc stop
    echo "Stopped. Named database and WP file volumes are preserved."
    ;;
  *)
    cat <<'HELP'
Usage:
  bash tools/tron-staging.sh init
  bash tools/tron-staging.sh status
  bash tools/tron-staging.sh prepare TRON_PUBLIC_RECEIVER [1.00]
  bash tools/tron-staging.sh preflight  # required BEFORE sending any funds
  bash tools/tron-staging.sh settle CONFIRMED_TRON_TX_HASH
  bash tools/tron-staging.sh stop

Requires a separate operator-controlled Linux Docker host with php, python3,
git and OpenSSL. No services publish host ports. Named volumes persist.
Never run 'docker compose down -v' / 'docker volume prune' during acceptance.
Never send funds to a sample/dummy address or share a private key/seed.
HELP
    exit 2
    ;;
esac
