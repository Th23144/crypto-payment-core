<?php
namespace CryptoPaymentRuntime\Database;

use PDO;

final class SqliteDatabase {
    public readonly PDO $pdo;

    public function __construct(string $path) {
        if (!extension_loaded('pdo_sqlite')) {
            throw new \RuntimeException('pdo_sqlite extension is required by the headless runtime.');
        }
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Could not create database directory.');
        }
        $this->pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->pdo->exec('PRAGMA journal_mode = WAL');
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
    }

    public function migrate(): void {
        $sql = <<<'SQL'
CREATE TABLE IF NOT EXISTS payments (
  payment_id TEXT PRIMARY KEY,
  external_reference TEXT NOT NULL UNIQUE,
  invoice_id TEXT NOT NULL UNIQUE,
  chain_code TEXT NOT NULL,
  token_code TEXT NOT NULL,
  token_decimals INTEGER NOT NULL,
  asset_fingerprint TEXT NULL,
  expected_amount_raw TEXT NOT NULL,
  receiver_address TEXT NOT NULL,
  fiat_currency TEXT NOT NULL,
  fiat_amount TEXT NOT NULL,
  created_at TEXT NOT NULL,
  status TEXT NOT NULL,
  transaction_hash TEXT NULL,
  paid_amount_raw TEXT NULL,
  paid_at TEXT NULL,
  confirmed_at TEXT NULL,
  failure_code TEXT NULL,
  allow_partial INTEGER NOT NULL DEFAULT 0,
  expires_at TEXT NULL,
  accept_late_payment INTEGER NOT NULL DEFAULT 0,
  track_overpayment INTEGER NOT NULL DEFAULT 0,
  min_partial_amount_raw TEXT NULL,
  grace_period_seconds INTEGER NOT NULL DEFAULT 0,
  quote_id TEXT NULL,
  updated_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_payments_status ON payments(status);
CREATE TABLE IF NOT EXISTS transactions (
  chain_code TEXT NOT NULL,
  tx_hash TEXT NOT NULL,
  payment_id TEXT NOT NULL,
  invoice_id TEXT NOT NULL,
  token_code TEXT NOT NULL,
  token_decimals INTEGER NOT NULL,
  amount_raw TEXT NOT NULL,
  from_address TEXT NOT NULL,
  to_address TEXT NOT NULL,
  block_number INTEGER NULL,
  block_time TEXT NULL,
  provider_payload_json TEXT NOT NULL,
  created_at TEXT NOT NULL,
  PRIMARY KEY(chain_code, tx_hash)
);
CREATE INDEX IF NOT EXISTS idx_transactions_payment ON transactions(payment_id);
CREATE TABLE IF NOT EXISTS quotes (
  quote_id TEXT PRIMARY KEY,
  idempotency_key TEXT NOT NULL UNIQUE,
  request_hash TEXT NOT NULL,
  chain_code TEXT NOT NULL,
  asset_code TEXT NOT NULL,
  asset_decimals INTEGER NOT NULL,
  asset_fingerprint TEXT NULL,
  fiat_currency TEXT NOT NULL,
  fiat_amount TEXT NOT NULL,
  fiat_per_asset_rate TEXT NOT NULL,
  base_amount_raw TEXT NOT NULL,
  expected_amount_raw TEXT NOT NULL,
  spread_bps INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL,
  expires_at TEXT NOT NULL,
  sources_json TEXT NOT NULL,
  rejected_sources_json TEXT NOT NULL,
  consumed_payment_id TEXT NULL,
  consumed_at TEXT NULL
);
CREATE INDEX IF NOT EXISTS idx_quotes_expires_at ON quotes(expires_at);
CREATE UNIQUE INDEX IF NOT EXISTS idx_quotes_consumed_payment
  ON quotes(consumed_payment_id)
  WHERE consumed_payment_id IS NOT NULL;
CREATE TABLE IF NOT EXISTS checkout_sessions (
  session_id TEXT PRIMARY KEY,
  public_token TEXT NOT NULL UNIQUE,
  idempotency_key TEXT NOT NULL UNIQUE,
  request_hash TEXT NOT NULL,
  payment_id TEXT NOT NULL,
  label TEXT NULL,
  message TEXT NULL,
  memo TEXT NULL,
  created_at TEXT NOT NULL,
  expires_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_checkout_sessions_payment ON checkout_sessions(payment_id);
CREATE INDEX IF NOT EXISTS idx_checkout_sessions_expires ON checkout_sessions(expires_at);
CREATE TABLE IF NOT EXISTS receiving_addresses (
  address_id TEXT PRIMARY KEY,
  chain_code TEXT NOT NULL,
  asset_code TEXT NOT NULL,
  network_code TEXT NOT NULL,
  address TEXT NOT NULL,
  label TEXT NULL,
  status TEXT NOT NULL DEFAULT 'available',
  assigned_payment_id TEXT NULL,
  created_at TEXT NOT NULL,
  assigned_at TEXT NULL,
  retired_at TEXT NULL,
  UNIQUE(chain_code, asset_code, network_code, address)
);
CREATE INDEX IF NOT EXISTS idx_receiving_addresses_available
  ON receiving_addresses(chain_code, asset_code, network_code, status, created_at);
CREATE UNIQUE INDEX IF NOT EXISTS idx_receiving_addresses_payment
  ON receiving_addresses(assigned_payment_id)
  WHERE assigned_payment_id IS NOT NULL;
CREATE TABLE IF NOT EXISTS receiving_address_derivations (
  chain_code TEXT NOT NULL,
  asset_code TEXT NOT NULL,
  network_code TEXT NOT NULL,
  descriptor_fingerprint TEXT NOT NULL,
  next_index INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL,
  PRIMARY KEY(chain_code, asset_code, network_code)
);
CREATE TABLE IF NOT EXISTS receiving_address_normalization_state (
  asset_fingerprint TEXT PRIMARY KEY,
  normalized_at TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS idempotency_keys (
  idempotency_key TEXT PRIMARY KEY,
  request_hash TEXT NOT NULL,
  payment_id TEXT NOT NULL,
  created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_idempotency_payment ON idempotency_keys(payment_id);
CREATE TABLE IF NOT EXISTS outbox_events (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  event_name TEXT NOT NULL,
  payload_json TEXT NOT NULL,
  occurred_at TEXT NOT NULL,
  delivered_at TEXT NULL,
  attempts INTEGER NOT NULL DEFAULT 0,
  last_error TEXT NULL,
  next_attempt_at TEXT NULL,
  lease_token TEXT NULL,
  lease_expires_at TEXT NULL
);
CREATE INDEX IF NOT EXISTS idx_outbox_pending ON outbox_events(delivered_at, id);
-- The watch-only worker has its own ledger. These are NOT settlement claims
-- and are never treated as evidence a WooCommerce order was paid.
CREATE TABLE IF NOT EXISTS watch_scan_state (
  scope_id TEXT PRIMARY KEY,
  chain_code TEXT NOT NULL,
  token_code TEXT NOT NULL,
  network_code TEXT NOT NULL,
  receiver_hex TEXT NOT NULL,
  contract_hex TEXT NOT NULL,
  provider_base TEXT NOT NULL,
  window_start_ms INTEGER NOT NULL,
  window_end_ms INTEGER NOT NULL,
  next_cursor TEXT NULL,
  completed_until_ms INTEGER NULL,
  updated_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_watch_scan_updated ON watch_scan_state(updated_at);
CREATE TABLE IF NOT EXISTS watch_observations (
  event_id TEXT PRIMARY KEY,
  scope_id TEXT NOT NULL,
  chain_code TEXT NOT NULL,
  token_code TEXT NOT NULL,
  transaction_hash TEXT NOT NULL,
  sender_hex TEXT NOT NULL,
  receiver_hex TEXT NOT NULL,
  contract_hex TEXT NOT NULL,
  amount_raw TEXT NOT NULL,
  block_timestamp_ms INTEGER NOT NULL,
  correlation_status TEXT NOT NULL,
  correlation_reason TEXT NOT NULL,
  matched_payment_id TEXT NULL,
  first_seen_at TEXT NOT NULL,
  FOREIGN KEY(scope_id) REFERENCES watch_scan_state(scope_id)
);
CREATE INDEX IF NOT EXISTS idx_watch_observations_hash ON watch_observations(chain_code, transaction_hash);
CREATE INDEX IF NOT EXISTS idx_watch_observations_payment ON watch_observations(matched_payment_id);
-- Independent verification audit, explicitly NOT a settlement authorization.
CREATE TABLE IF NOT EXISTS watch_receipt_reviews (
  event_id TEXT PRIMARY KEY,
  status TEXT NOT NULL,
  reason TEXT NOT NULL,
  inspected_payment_id TEXT NULL,
  checked_at TEXT NOT NULL,
  attempts INTEGER NOT NULL,
  next_attempt_at TEXT NULL,
  verified_block_time TEXT NULL,
  FOREIGN KEY(event_id) REFERENCES watch_observations(event_id)
);
CREATE INDEX IF NOT EXISTS idx_watch_reviews_retry ON watch_receipt_reviews(status,next_attempt_at);
CREATE TABLE IF NOT EXISTS watch_solidified_reviews (
  event_id TEXT PRIMARY KEY,
  status TEXT NOT NULL,
  reason TEXT NOT NULL,
  inspected_payment_id TEXT NULL,
  checked_at TEXT NOT NULL,
  attempts INTEGER NOT NULL,
  next_attempt_at TEXT NULL,
  solidified_block_number INTEGER NULL,
  solidified_block_time TEXT NULL,
  FOREIGN KEY(event_id) REFERENCES watch_observations(event_id)
);
CREATE INDEX IF NOT EXISTS idx_watch_solidified_retry ON watch_solidified_reviews(status,next_attempt_at);
SQL;
        $this->pdo->exec($sql);

        // SQLite cannot drop the original three-column UNIQUE constraint.
        // Rebuild the table transactionally without changing address assignment,
        // retirement, identifiers or timestamps.
        $schema = (string)$this->pdo->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='receiving_addresses'")->fetchColumn();
        $oldUnique = '/UNIQUE\\s*\\(\\s*chain_code\\s*,\\s*asset_code\\s*,\\s*address\\s*\\)/i';
        if (preg_match($oldUnique, $schema) === 1) {
            // Keep the transaction visible to PDO on PHP 8.1+, while
            // acquiring the SQLite writer reservation before reading schema.
            // Manual BEGIN IMMEDIATE can leave PDO::inTransaction() unaware,
            // preventing the exception handler from rolling back a failed
            // legacy-table rebuild.
            $this->pdo->beginTransaction();
            try {
                $this->pdo->exec('UPDATE receiving_addresses SET assigned_payment_id=assigned_payment_id WHERE 1=0');
                // Another process may have completed the migration while waiting.
                $current = (string)$this->pdo->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='receiving_addresses'")->fetchColumn();
                if (preg_match($oldUnique, $current) === 1) {
                    $this->pdo->exec(<<<'MIGRATE'
CREATE TABLE receiving_addresses_network_v2 (
 address_id TEXT PRIMARY KEY,
 chain_code TEXT NOT NULL,
 asset_code TEXT NOT NULL,
 network_code TEXT NOT NULL,
 address TEXT NOT NULL,
 label TEXT NULL,
 status TEXT NOT NULL DEFAULT 'available',
 assigned_payment_id TEXT NULL,
 created_at TEXT NOT NULL,
 assigned_at TEXT NULL,
 retired_at TEXT NULL,
 UNIQUE(chain_code, asset_code, network_code, address)
);
INSERT INTO receiving_addresses_network_v2 SELECT
 address_id,chain_code,asset_code,network_code,address,label,status,
 assigned_payment_id,created_at,assigned_at,retired_at
 FROM receiving_addresses;
DROP TABLE receiving_addresses;
ALTER TABLE receiving_addresses_network_v2 RENAME TO receiving_addresses;
CREATE INDEX idx_receiving_addresses_available
 ON receiving_addresses(chain_code,asset_code,network_code,status,created_at);
CREATE UNIQUE INDEX idx_receiving_addresses_payment
 ON receiving_addresses(assigned_payment_id)
 WHERE assigned_payment_id IS NOT NULL;
MIGRATE);
                }
                $this->pdo->commit();
            } catch (\Throwable $e) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                throw $e;
            }
        }

        // Forward-compatible additive migrations.
        $paymentColumns = $this->pdo->query('PRAGMA table_info(payments)')->fetchAll();
        $paymentNames = array_map(static fn(array $row): string => (string) $row['name'], $paymentColumns ?: array());
        if (!in_array('asset_fingerprint', $paymentNames, true)) {
            $this->pdo->exec('ALTER TABLE payments ADD COLUMN asset_fingerprint TEXT NULL');
        }
        if (!in_array('allow_partial', $paymentNames, true)) {
            $this->pdo->exec('ALTER TABLE payments ADD COLUMN allow_partial INTEGER NOT NULL DEFAULT 0');
        }
        if (!in_array('expires_at', $paymentNames, true)) {
            $this->pdo->exec('ALTER TABLE payments ADD COLUMN expires_at TEXT NULL');
        }
        if (!in_array('accept_late_payment', $paymentNames, true)) {
            $this->pdo->exec('ALTER TABLE payments ADD COLUMN accept_late_payment INTEGER NOT NULL DEFAULT 0');
        }
        if (!in_array('track_overpayment', $paymentNames, true)) {
            $this->pdo->exec('ALTER TABLE payments ADD COLUMN track_overpayment INTEGER NOT NULL DEFAULT 0');
        }
        if (!in_array('min_partial_amount_raw', $paymentNames, true)) {
            $this->pdo->exec('ALTER TABLE payments ADD COLUMN min_partial_amount_raw TEXT NULL');
        }
        if (!in_array('grace_period_seconds', $paymentNames, true)) {
            $this->pdo->exec('ALTER TABLE payments ADD COLUMN grace_period_seconds INTEGER NOT NULL DEFAULT 0');
        }
        if (!in_array('quote_id', $paymentNames, true)) {
            $this->pdo->exec('ALTER TABLE payments ADD COLUMN quote_id TEXT NULL');
        }
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_payments_expires_at ON payments(expires_at)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_payments_quote_id ON payments(quote_id)');

        $columns = $this->pdo->query('PRAGMA table_info(outbox_events)')->fetchAll();
        $names = array_column($columns, 'name');
        $required = ['next_attempt_at', 'lease_token', 'lease_expires_at'];
        if (array_diff($required, $names)) {
            // Reserve the SQLite writer before re-reading the schema. Concurrent
            // legacy starts must not both execute the same ALTER TABLE.
            $this->pdo->beginTransaction();
            try {
                $this->pdo->exec('UPDATE outbox_events SET attempts=attempts WHERE 1=0');
                $names = array_column($this->pdo->query('PRAGMA table_info(outbox_events)')->fetchAll(), 'name');
                foreach ($required as $column) {
                    if (!in_array($column, $names, true)) {
                        $this->pdo->exec('ALTER TABLE outbox_events ADD COLUMN '.$column.' TEXT NULL');
                    }
                }
                $this->pdo->commit();
            } catch (\Throwable $e) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                throw $e;
            }
        }
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_outbox_lease ON outbox_events(delivered_at,lease_expires_at,id)');
    }
}
