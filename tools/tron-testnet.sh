#!/usr/bin/env bash
# Dedicated Nile/Shasta chain-test stack: zero real value, NEVER mainnet.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
COMPOSE="$ROOT/deploy/tron-testnet/compose.yaml"
action="${1:-}"
mode="${2:-}"
[[ "$mode" == nile || "$mode" == shasta ]] || {
  echo "ERROR: second argument must be nile or shasta (never mainnet)." >&2; exit 2;
}
PROJECT="cpc-tron-$mode-staging"
ENV_FILE="$ROOT/deploy/tron-testnet/.env.$mode.local"
die() { echo "ERROR: $*" >&2; exit 1; }
need() { command -v "$1" >/dev/null || die "Missing $1"; }
dc() { docker compose -p "$PROJECT" --env-file "$ENV_FILE" -f "$COMPOSE" "$@"; }
wp() { dc exec -T wordpress wp --allow-root --path=/var/www/html "$@"; }
ensure_identity() {
  local service id project config
  for service in database wordpress; do
    id="$(dc ps -q "$service")"
    [[ -n "$id" ]] || die "Testnet $service not running for $mode."
    project="$(docker inspect --format '{{index .Config.Labels "com.docker.compose.project"}}' "$id")"
    [[ "$project" == "$PROJECT" ]] || die "Wrong Compose project identity."
    [[ "$(docker inspect --format '{{.State.Running}}' "$id")" == true ]] || die "$service is stopped."
    [[ -z "$(docker port "$id")" ]] || die "Unsafe host-published port."
  done
  [[ "$(dc exec -T database printenv MARIADB_DATABASE)" == cpc_tron_testnet ]] ||
    die "Wrong database identity."
}
ready() {
  [[ -s "$ENV_FILE" ]] || die "Run init $mode first."
  ensure_identity
  [[ "$(wp eval 'echo wp_get_environment_type();' --skip-themes)" == staging ]] ||
    die "Refusing a non-staging WP instance."
}
prevent_cross_project() {
  local other=nile
  [[ "$mode" == nile ]] && other=shasta
  [[ -z "$(docker ps -q -f "label=com.docker.compose.project=cpc-tron-$other-staging")" ]] ||
    die "Stop the other testnet via this script before starting $mode (shared host memory)."
  local existing config
  while IFS= read -r existing; do
    [[ -z "$existing" ]] && continue
    config="$(docker inspect --format '{{index .Config.Labels "com.docker.compose.project.config_files"}}' "$existing")"
    [[ "$config" == "$COMPOSE" ]] ||
      die "Compose project name collision: $PROJECT is from another config. Refusing to touch."
  done < <(docker ps -aq -f "label=com.docker.compose.project=$PROJECT")
}
launch_php() {
  local verb="$1" receiver="${2:-}" contract="${3:-}" amount="${4:-}" tx="${5:-}"
  dc exec -T -e CPC_TESTNET_ACK=TEST_TOKENS_ONLY -e CPC_WP_ROOT=/var/www/html \
    -e "CPC_TRON_TESTNET_MODE=$mode" \
    -e "CPC_TRON_RECEIVER=$receiver" \
    -e "CPC_TRON_TESTNET_CONTRACT=$contract" \
    -e "CPC_TRON_AMOUNT_USDT=$amount" -e "CPC_TRON_TX_HASH=$tx" \
    wordpress php /cpc-repository/tests/live/woo-tron-testnet.php "$verb"
}
case "$action" in
  init)
    [[ $# -eq 2 ]] || die "Usage: $0 init nile|shasta"
    for dep in docker openssl php python3 git; do need "$dep"; done
    docker compose version >/dev/null || die "Docker Compose is required."
    prevent_cross_project
    if [[ ! -f "$ENV_FILE" ]]; then
      umask 077
      {
        printf 'CPC_TESTNET_DB_PASSWORD=%s\n' "$(openssl rand -hex 24)"
        printf 'CPC_TESTNET_DB_ROOT_PASSWORD=%s\n' "$(openssl rand -hex 24)"
        printf 'CPC_TESTNET_WP_ADMIN_PASSWORD=%s\n' "$(openssl rand -hex 24)"
      } > "$ENV_FILE"
      chmod 0600 "$ENV_FILE"
    fi
    # The file contains only locally generated hex values; no wallet secrets.
    # shellcheck disable=SC1090
    source "$ENV_FILE"
    [[ -n "${CPC_TESTNET_DB_PASSWORD:-}" && -n "${CPC_TESTNET_WP_ADMIN_PASSWORD:-}" ]] ||
      die "Local testnet credentials unreadable."
    dc up -d --build
    for i in $(seq 1 40); do
      if dc exec -T wordpress test -r /var/www/html/wp-load.php >/dev/null 2>&1; then break; fi
      sleep 2
    done
    dc exec -T wordpress test -r /var/www/html/wp-load.php ||
      die "WordPress not ready."
    if ! wp core is-installed --skip-plugins --skip-themes >/dev/null 2>&1; then
      wp core install --skip-email \
        --url="http://cpc-tron-$mode.invalid" \
        --title="Crypto Payment isolated $mode testnet staging" \
        --admin_user=cpc_testnet_operator \
        --admin_password="$CPC_TESTNET_WP_ADMIN_PASSWORD" \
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
      [[ -s "$file" ]] || die "Built Core-powered Woo plugin missing."
      dc cp "$file" wordpress:/tmp/cpc-testnet-woo.zip
      wp plugin install /tmp/cpc-testnet-woo.zip --activate
      dc exec -T wordpress rm -f /tmp/cpc-testnet-woo.zip
    else
      wp plugin activate spatial-flow-crypto-pay
    fi
    ready
    [[ "$(wp eval 'echo SF_Crypto_Pay_Core_Application::available()?"yes":"no";')" == yes ]] ||
      die "Core-backed Woo adapter not available."
    echo "CPC_TRON_TESTNET_STAGING_READY=PASS ($mode; no funds; no published ports)"
    ;;
  status)
    [[ $# -eq 2 ]] || die "Usage: $0 status nile|shasta"
    ready
    dc exec -T -e "CPC_TRON_TESTNET_MODE=$mode" wordpress wp --allow-root --path=/var/www/html eval '
      $mode=getenv("CPC_TRON_TESTNET_MODE");
      $key="cpc_tron_".$mode."_testnet_acceptance_v1";
      $record=get_option($key,false);
      if(!is_array($record)){echo "CPC_TRON_TESTNET_STATUS=no_invoice\n";return;}
      $id=(int)($record["order_id"]??0);
      $order=wc_get_order($id);
      $invoice=SF_Crypto_Pay_Invoice_Service::get_invoice((string)($record["invoice_id"]??""),$id);
      echo "CPC_TRON_TESTNET_STATUS=".wp_json_encode([
        "network"=>$mode, "stage"=>$record["stage"]??"",
        "order_id"=>$id,"invoice_id"=>$record["invoice_id"]??"",
        "invoice_status"=>is_object($invoice)?$invoice->status:"missing",
        "woo_paid"=>$order instanceof WC_Order?$order->is_paid():false,
      ])."\n";
    ' --skip-themes
    ;;
  prepare)
    [[ $# -eq 4 || $# -eq 5 ]] || die "Usage: $0 prepare nile|shasta PUBLIC_RECEIVER TESTNET_USDT_CONTRACT [1.00]"
    ready
    [[ "$3" =~ ^T[1-9A-HJ-NP-Za-km-z]{33}$ && "$4" =~ ^T[1-9A-HJ-NP-Za-km-z]{33}$ ]] ||
      die "Requires public Base58Check T... receiver & contract addresses."
    amount="${5:-1.00}"
    [[ "$amount" =~ ^(0|[1-5])(\.[0-9]{1,2})?$ ]] || die "Invalid small test amount."
    launch_php prepare "$3" "$4" "$amount"
    ;;
  preflight)
    [[ $# -eq 3 ]] || die "Usage: $0 preflight nile|shasta TESTNET_USDT_CONTRACT"
    ready
    launch_php preflight "" "$3"
    ;;
  settle)
    [[ $# -eq 4 ]] || die "Usage: $0 settle nile|shasta TESTNET_USDT_CONTRACT CONFIRMED_64_HEX_TX"
    ready
    [[ "$4" =~ ^[a-fA-F0-9]{64}$ ]] || die "Invalid confirmed public testnet hash."
    launch_php settle "" "$3" "" "$4"
    ;;
  stop)
    [[ $# -eq 2 ]] || die "Usage: $0 stop nile|shasta"
    [[ -f "$ENV_FILE" ]] || die "No testnet credentials to stop."
    # WordPress/Apache may need longer than Docker Desktop's short inherited
    # stop timeout. Only this explicitly named TESTNET Compose project is stopped.
    # Named volumes are preserved and mainnet/unrelated containers untouched.
    dc stop --timeout 30
    echo "CPC_TRON_TESTNET_STOPPED=$mode (30s graceful timeout; named volumes preserved)"
    ;;
  *) die "Usage: $0 init|status|stop nile|shasta; prepare MODE RECEIVER CONTRACT [AMOUNT]; preflight MODE CONTRACT; settle MODE CONTRACT TX" ;;
esac
