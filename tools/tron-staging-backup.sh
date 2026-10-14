#!/usr/bin/env bash
# Issue #3: non-destructive backup of ONLY the isolated staging Compose stack.
# No restore, container restart, pruning, or other-project interaction.
set -euo pipefail
umask 077
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ENV_FILE="$ROOT/deploy/tron-staging/.env.local"
COMPOSE="$ROOT/deploy/tron-staging/compose.yaml"
DEFAULT_BACKUP_ROOT="$HOME/cpc-tron-staging-backups"

die() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }
dc() { docker compose --env-file "$ENV_FILE" -f "$COMPOSE" "$@"; }

verify_backup() {
  local dir="$1"
  [[ -d "$dir" && ! -L "$dir" ]] || die "Backup directory is missing or a symlink."
  for name in database.sql wordpress.tar.gz staging.env metadata.txt checksums.sha256; do
    [[ -f "$dir/$name" && ! -L "$dir/$name" && -s "$dir/$name" ]] ||
      die "Missing or empty backup component: $name"
  done
  (cd "$dir" && sha256sum --status -c checksums.sha256) ||
    die "Backup SHA-256 integrity check failed."
  tar -tzf "$dir/wordpress.tar.gz" >/dev/null ||
    die "WordPress archive is damaged."
  tar -tzf "$dir/wordpress.tar.gz" | grep -Fx './wp-load.php' >/dev/null ||
    die "WordPress archive does not contain wp-load.php."
  grep -Fq 'CREATE TABLE' "$dir/database.sql" ||
    die "Database export contains no table definitions."
  grep -Fq 'CPC_STAGING_BACKUP_FORMAT=1' "$dir/metadata.txt" ||
    die "Unknown backup format."
  printf 'CPC_STAGING_BACKUP_VERIFY=PASS (SHA-256 + SQL/archive structure; no restore)\n'
}

check_live_source() {
  command -v docker >/dev/null || die "Docker CLI is required."
  [[ -f "$ENV_FILE" && ! -L "$ENV_FILE" ]] ||
    die "Private staging credentials missing or unsafe."
  docker compose version >/dev/null || die "Docker Compose is required."
  local service id project published
  for service in database wordpress; do
    id="$(dc ps -q "$service")"
    [[ -n "$id" ]] || die "Staging $service is not running."
    project="$(docker inspect --format '{{index .Config.Labels "com.docker.compose.project"}}' "$id")"
    [[ "$project" == cpc-tron-live-staging ]] ||
      die "Refusing a non-staging Compose project."
    [[ "$(docker inspect --format '{{.State.Running}}' "$id")" == true ]] ||
      die "Staging $service is stopped."
    published="$(docker port "$id")"
    [[ -z "$published" ]] ||
      die "Staging $service unexpectedly has published ports."
  done
  [[ "$(dc exec -T database printenv MARIADB_DATABASE)" == cpc_tron_staging ]] ||
    die "Database does not match dedicated staging identity."
  local env_type
  env_type="$(dc exec -T wordpress wp --allow-root --path=/var/www/html eval 'echo wp_get_environment_type();' --skip-themes)"
  [[ "$env_type" == staging ]] || die "WordPress is not marked staging."
}

perform_backup() {
  local target_root="$1"
  [[ -n "$target_root" ]] || die "Backup destination cannot be empty."
  target_root="$(realpath -m -- "$target_root")"
  case "$target_root" in
    "$ROOT"|"$ROOT"/*) die "Destination must be outside the Git repository." ;;
  esac
  [[ ! -L "$target_root" ]] || die "Backup root cannot be a symlink."
  [[ -d "$target_root" || ! -e "$target_root" ]] ||
    die "Backup root is not a directory."
  check_live_source
  mkdir -p -- "$target_root"
  chmod 0700 "$target_root"
  local tmp final stamp
  tmp="$(mktemp -d "$target_root/.incomplete.XXXXXXXX")"
  # Remove only this tool's new incomplete folder on error.
  trap 'if [[ -n "${tmp:-}" && -d "$tmp" ]]; then rm -rf -- "$tmp"; fi' EXIT

  # MariaDB's transaction-consistent logical export; no password in argv/log.
  dc exec -T database sh -ec '
    export MYSQL_PWD="$MARIADB_PASSWORD"
    exec mariadb-dump --host=127.0.0.1 --user="$MARIADB_USER" \
      --single-transaction --quick --skip-lock-tables --hex-blob \
      --no-tablespaces "$MARIADB_DATABASE"
  ' > "$tmp/database.sql"

  # Files from THIS staging WordPress volume only, never from LocalWP.
  dc exec -T wordpress tar -C /var/www/html -czf - . > "$tmp/wordpress.tar.gz"
  # Contains staging secrets necessary for recovery. Keep strictly local.
  cp -- "$ENV_FILE" "$tmp/staging.env"
  stamp="$(date -u +%Y%m%dT%H%M%SZ)"
  {
    printf 'CPC_STAGING_BACKUP_FORMAT=1\n'
    printf 'BACKUP_UTC=%s\n' "$stamp"
    printf 'COMPOSE_PROJECT=cpc-tron-live-staging\n'
    printf 'DATABASE=cpc_tron_staging\n'
    printf 'SOURCE_COMMIT=%s\n' "$(git -C "$ROOT" rev-parse HEAD 2>/dev/null || printf unknown)"
    printf 'VERIFY_SCOPE=checksums_and_archive_not_restore\n'
  } > "$tmp/metadata.txt"
  chmod 0600 "$tmp"/*
  (cd "$tmp" && sha256sum database.sql wordpress.tar.gz staging.env metadata.txt > checksums.sha256)
  verify_backup "$tmp"
  final="$target_root/staging-$stamp-$$"
  [[ ! -e "$final" ]] || die "Backup name collision; refusing to overwrite."
  mv -- "$tmp" "$final"
  tmp=''
  trap - EXIT
  printf 'CPC_STAGING_BACKUP_CREATED=%s\n' "$final"
  printf 'CPC_STAGING_BACKUP_SENSITIVE=YES (database, WordPress files, staging credentials)\n'
  printf 'CPC_STAGING_BACKUP_RESTORE_TESTED=NO\n'
}

[[ $# -ge 1 ]] || die "Usage: $0 backup [root] | verify /path/to/backup"
case "$1" in
  backup)
    [[ $# -le 2 ]] || die "Usage: $0 backup [backup_root_outside_repository]"
    perform_backup "${2:-$DEFAULT_BACKUP_ROOT}"
    ;;
  verify)
    [[ $# -eq 2 ]] || die "Usage: $0 verify /path/to/backup_directory"
    verify_backup "$2"
    ;;
  *) die "Usage: $0 backup [root] | verify /path/to/backup" ;;
esac
