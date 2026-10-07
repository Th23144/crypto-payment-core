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
CREATE TABLE IF NOT EXISTS idempotency_keys (
  idempotency_key TEXT PRIMARY KEY,
  request_hash TEXT NOT NULL,
  payment_id TEXT NOT NULL,
  created_at TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS outbox_events (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  event_name TEXT NOT NULL,
  payload_json TEXT NOT NULL,
  occurred_at TEXT NOT NULL,
  delivered_at TEXT NULL,
  attempts INTEGER NOT NULL DEFAULT 0,
  last_error TEXT NULL,
  next_attempt_at TEXT NULL
);
CREATE INDEX IF NOT EXISTS idx_outbox_pending ON outbox_events(delivered_at, id);
SQL;
        $this->pdo->exec($sql);
        $this->migrateReceivingAddressIdentity();

        // Keep this lookup index aligned with the network-scoped pool identity
        // even on databases created before the migration above existed.
        $this->pdo->exec('DROP INDEX IF EXISTS idx_receiving_addresses_available');
        $this->pdo->exec(
            'CREATE INDEX idx_receiving_addresses_available
             ON receiving_addresses(chain_code, asset_code, network_code, status, created_at)'
        );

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
        $names = array_map(static fn(array $row): string => (string) $row['name'], $columns ?: array());
        if (!in_array('next_attempt_at', $names, true)) {
            $this->pdo->exec('ALTER TABLE outbox_events ADD COLUMN next_attempt_at TEXT NULL');
        }
    }

    private function migrateReceivingAddressIdentity(): void {
        $indexes = $this->pdo->query('PRAGMA index_list(receiving_addresses)')->fetchAll() ?: array();
        $legacyUnique = false;
        foreach ($indexes as $index) {
            if (empty($index['unique'])) {
                continue;
            }
            $name = str_replace('"', '""', (string) ($index['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $columns = $this->pdo->query('PRAGMA index_info("' . $name . '")')->fetchAll() ?: array();
            $names = array_map(static fn(array $row): string => (string) ($row['name'] ?? ''), $columns);
            if ($names === array('chain_code','asset_code','address')) {
                $legacyUnique = true;
                break;
            }
        }
        if (!$legacyUnique) {
            return;
        }

        $started = false;
        if (!$this->pdo->inTransaction()) {
            $this->pdo->beginTransaction();
            $started = true;
        }
        try {
            $this->pdo->exec('DROP TABLE IF EXISTS receiving_addresses_v2');
            $this->pdo->exec(<<<'SQL'
CREATE TABLE receiving_addresses_v2 (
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
)
SQL);
            $this->pdo->exec(
                'INSERT INTO receiving_addresses_v2(
                   address_id,chain_code,asset_code,network_code,address,label,status,
                   assigned_payment_id,created_at,assigned_at,retired_at
                 )
                 SELECT
                   address_id,chain_code,asset_code,network_code,address,label,status,
                   assigned_payment_id,created_at,assigned_at,retired_at
                 FROM receiving_addresses'
            );
            $this->pdo->exec('DROP TABLE receiving_addresses');
            $this->pdo->exec('ALTER TABLE receiving_addresses_v2 RENAME TO receiving_addresses');
            $this->pdo->exec(
                'CREATE UNIQUE INDEX idx_receiving_addresses_payment
                 ON receiving_addresses(assigned_payment_id)
                 WHERE assigned_payment_id IS NOT NULL'
            );
            if ($started && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($started && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
