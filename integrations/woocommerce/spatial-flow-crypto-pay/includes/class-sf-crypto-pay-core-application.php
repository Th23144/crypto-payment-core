<?php
/**
 * WooCommerce adapter for the platform-neutral Crypto Payment Core application.
 *
 * M5 keeps all V0.3.0 database tables and order meta keys intact. These adapters
 * implement Core ports over the existing WooCommerce/WordPress persistence and
 * locking primitives so the Core application service owns payment verification,
 * duplicate-transaction enforcement and invoice state transitions.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('SF_Crypto_Pay_Core_Application')) {
    final class SF_Crypto_Pay_Core_Application {
        /** @var string */
        private static $last_backend = 'none';


        /**
         * Create/reuse a WooCommerce payment through the common Core create flow.
         * Woo-specific auxiliary columns (expiry/customer email) are carried only
         * by the persistence adapter and do not leak into the Core domain model.
         *
         * @param object $order WC_Order.
         * @param array $spec Immutable invoice/payment creation values.
         * @return object|WP_Error PaymentOperationResult.
         */
        public static function create_payment($order, $spec) {
            if (!self::available()) {
                self::$last_backend = 'unavailable';
                return new WP_Error('sf_crypto_core_application_unavailable', 'Crypto Payment Core application is unavailable.');
            }
            if (!$order || !is_object($order) || !method_exists($order, 'get_id')) {
                return new WP_Error('sf_crypto_invalid_order', 'Invalid WooCommerce order.');
            }

            $blogId = function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 1;
            $orderId = (int) $order->get_id();
            $paymentId = 'woo:' . $blogId . ':' . $orderId;
            $externalReference = 'woocommerce:' . $blogId . ':' . $orderId;

            try {
                $service = self::build_service($order, null, array(
                    'expires_at' => isset($spec['expires_at']) ? (string) $spec['expires_at'] : null,
                    'customer_email' => isset($spec['customer_email']) ? (string) $spec['customer_email'] : null,
                ));
                self::$last_backend = 'core_application';
                return $service->create(new \CryptoPaymentCore\Application\Command\CreatePayment(
                    $paymentId,
                    (string) $spec['invoice_id'],
                    $externalReference,
                    strtoupper((string) $spec['chain_code']),
                    strtoupper((string) $spec['token_code']),
                    isset($spec['token_decimals']) ? (int) $spec['token_decimals'] : 6,
                    (string) $spec['expected_amount_raw'],
                    (string) $spec['receiver_address'],
                    strtoupper((string) $spec['fiat_currency']),
                    (string) $spec['fiat_amount']
                ));
            } catch (\Throwable $e) {
                self::$last_backend = 'core_application_error';
                return new WP_Error('sf_crypto_core_application_failed', 'Crypto invoice could not be created safely.');
            }
        }

        /**
         * Submit a transaction through the common PaymentApplicationService.
         *
         * @param object $order WC_Order.
         * @param object $invoice Legacy invoice row.
         * @param string $tx_hash Transaction hash.
         * @return object|WP_Error PaymentOperationResult.
         */
        public static function submit_transaction($order, $invoice, $tx_hash) {
            if (!self::available()) {
                self::$last_backend = 'unavailable';
                return new WP_Error('sf_crypto_core_application_unavailable', 'Crypto Payment Core application is unavailable.');
            }

            $payment = SF_Crypto_Pay_Domain_Mapper::to_core_payment($order, $invoice);
            if (is_wp_error($payment)) {
                return $payment;
            }

            try {
                $service = self::build_service($order, $invoice);
                self::$last_backend = 'core_application';
                return $service->submit(new \CryptoPaymentCore\Application\Command\SubmitTransaction(
                    $payment->id(),
                    strtolower(trim((string) $tx_hash))
                ));
            } catch (\Throwable $e) {
                self::$last_backend = 'core_application_error';
                return new WP_Error('sf_crypto_core_application_failed', 'Crypto payment processing requires store review.');
            }
        }


        /**
         * Ensure a Core-confirmed legacy invoice also has the transaction-ledger
         * row expected by V0.3.0. This is primarily an interrupted-settlement
         * recovery bridge; ordinary Core confirmation already claims the row.
         *
         * @return true|WP_Error
         */
        public static function ensure_confirmed_transaction($order, $invoice, $tx_hash) {
            if (!self::available() || !$order || !$invoice) {
                return new WP_Error('sf_crypto_core_application_unavailable', 'Crypto Payment Core application is unavailable.');
            }
            try {
                $repo = self::transaction_repository();
                $chain = (string) $invoice->chain_code;
                $tx_hash = strtolower(trim((string) $tx_hash));
                $blogId = function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 1;
                $paymentId = 'woo:' . $blogId . ':' . (int) $order->get_id();

                // Do not use findByChainAndHash() here: its M5 compatibility
                // lookup intentionally treats an invoice-only reference as a
                // claimed transaction for duplicate preflight. Recovery needs
                // to backfill the actual transaction-ledger row, so claim() is
                // the authoritative idempotent operation.
                $amountRaw = isset($invoice->paid_amount_raw) && '' !== (string) $invoice->paid_amount_raw && '0' !== (string) $invoice->paid_amount_raw
                    ? (string) $invoice->paid_amount_raw
                    : (string) $invoice->expected_amount_raw;
                $createdAt = new \DateTimeImmutable(
                    !empty($invoice->created_at) ? (string) $invoice->created_at : 'now',
                    new \DateTimeZone('UTC')
                );
                $transaction = new \CryptoPaymentCore\Domain\Transaction\Transaction(
                    $paymentId,
                    (string) $invoice->invoice_id,
                    $chain,
                    $tx_hash,
                    new \CryptoPaymentCore\Domain\Payment\TokenAmount((string) $invoice->token_code, $amountRaw, 6),
                    '',
                    (string) $invoice->receiver_address,
                    null,
                    null,
                    array('recovery' => true),
                    $createdAt
                );
                $repo->claim($transaction);
                return true;
            } catch (\CryptoPaymentCore\Domain\Exception\TransactionConflict $e) {
                return new WP_Error('duplicate_tx', 'This transaction has already been used for another order.');
            } catch (\Throwable $e) {
                return new WP_Error('transaction_record_failed', 'Verified transaction could not be recorded safely.');
            }
        }

        /** @return string */
        public static function last_backend() {
            return self::$last_backend;
        }

        /** @return bool */
        public static function available() {
            return class_exists('SF_Crypto_Pay_Core_Bridge')
                && SF_Crypto_Pay_Core_Bridge::core_available()
                && class_exists('SF_Crypto_Pay_Domain_Mapper')
                && class_exists('CryptoPaymentCore\\Application\\PaymentApplicationService')
                && class_exists('CryptoPaymentCore\\Application\\Command\\SubmitTransaction')
                && interface_exists('CryptoPaymentCore\\Contracts\\PaymentRepository')
                && interface_exists('CryptoPaymentCore\\Contracts\\TransactionRepository')
                && interface_exists('CryptoPaymentCore\\Contracts\\LockManager')
                && interface_exists('CryptoPaymentCore\\Contracts\\Clock')
                && interface_exists('CryptoPaymentCore\\Contracts\\EventPublisher')
                && interface_exists('CryptoPaymentCore\\Contracts\\VerifierRegistry');
        }

        /**
         * Parse order ID from Core Woo payment/external identifiers.
         *
         * @param string $reference Core identifier.
         * @return int
         */
        public static function order_id_from_reference($reference) {
            $reference = (string) $reference;
            if (preg_match('/^(?:woo|woocommerce):[0-9]+:([0-9]+)$/', $reference, $matches)) {
                return absint($matches[1]);
            }
            return 0;
        }

        /** @return \CryptoPaymentCore\Application\PaymentApplicationService */
        private static function build_service($order, $invoice, $creation_context = array()) {
            return new \CryptoPaymentCore\Application\PaymentApplicationService(
                self::payment_repository($order, $invoice, $creation_context),
                self::transaction_repository(),
                self::lock_manager(),
                self::clock(),
                self::event_publisher(),
                self::verifier_registry()
            );
        }

        /** @return \CryptoPaymentCore\Contracts\PaymentRepository */
        private static function payment_repository($seed_order, $seed_invoice, $creation_context = array()) {
            return new class($seed_order, $seed_invoice, $creation_context) implements \CryptoPaymentCore\Contracts\PaymentRepository {
                private $seedOrder;
                private $seedInvoice;
                private $creationContext;

                public function __construct($seedOrder, $seedInvoice, $creationContext) {
                    $this->seedOrder = $seedOrder;
                    $this->seedInvoice = $seedInvoice;
                    $this->creationContext = is_array($creationContext) ? $creationContext : array();
                }

                public function findById(string $paymentId): ?\CryptoPaymentCore\Domain\Payment\Payment {
                    $orderId = SF_Crypto_Pay_Core_Application::order_id_from_reference($paymentId);
                    if (!$orderId || !function_exists('wc_get_order')) {
                        return null;
                    }
                    $order = wc_get_order($orderId);
                    if (!$order && $this->seedOrder && method_exists($this->seedOrder, 'get_id') && (int) $this->seedOrder->get_id() === $orderId) {
                        $order = $this->seedOrder;
                    }
                    $invoiceId = $this->seedInvoice && isset($this->seedInvoice->invoice_id) ? (string) $this->seedInvoice->invoice_id : '';
                    $invoice = class_exists('SF_Crypto_Pay_Invoice_Service') && $invoiceId
                        ? SF_Crypto_Pay_Invoice_Service::get_invoice($invoiceId, $orderId)
                        : null;
                    if (!$invoice && !$invoiceId && class_exists('SF_Crypto_Pay_Invoice_Service')) {
                        $invoice = SF_Crypto_Pay_Invoice_Service::get_current_invoice($orderId);
                        if ($invoice && 'cancelled' === (string) $invoice->status) {
                            $invoice = null;
                        }
                    }
                    if (!$invoice && $this->seedInvoice && isset($this->seedInvoice->order_id) && (int) $this->seedInvoice->order_id === $orderId) {
                        $invoice = $this->seedInvoice;
                    }
                    if (!$order || !$invoice) {
                        return null;
                    }
                    $payment = SF_Crypto_Pay_Domain_Mapper::to_core_payment($order, $invoice);
                    if (is_wp_error($payment) || !hash_equals($paymentId, $payment->id())) {
                        return null;
                    }
                    return $payment;
                }

                public function findByExternalReference(string $externalReference): ?\CryptoPaymentCore\Domain\Payment\Payment {
                    $orderId = SF_Crypto_Pay_Core_Application::order_id_from_reference($externalReference);
                    if (!$orderId) {
                        return null;
                    }
                    $blogId = function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 1;
                    return $this->findById('woo:' . $blogId . ':' . $orderId);
                }

                public function save(\CryptoPaymentCore\Domain\Payment\Payment $payment): void {
                    $orderId = SF_Crypto_Pay_Core_Application::order_id_from_reference($payment->id());
                    if (!$orderId || !function_exists('wc_get_order')) {
                        throw new \RuntimeException('WooCommerce order mapping is unavailable.');
                    }
                    $order = wc_get_order($orderId);
                    if (!$order) {
                        throw new \RuntimeException('WooCommerce order could not be loaded.');
                    }

                    $projection = SF_Crypto_Pay_Domain_Mapper::legacy_projection($payment);
                    if (is_wp_error($projection)) {
                        throw new \RuntimeException($projection->get_error_message());
                    }

                    $invoiceData = $projection['invoice'];
                    $existingInvoice = SF_Crypto_Pay_Invoice_Service::get_invoice($payment->invoice()->id(), $orderId);
                    if ($existingInvoice) {
                        $extra = array(
                            'tx_hash' => '' !== (string) $invoiceData['tx_hash'] ? (string) $invoiceData['tx_hash'] : null,
                            'paid_amount_decimal' => (string) $invoiceData['paid_amount_decimal'],
                            'paid_amount_raw' => (string) $invoiceData['paid_amount_raw'],
                            'paid_at' => $invoiceData['paid_at'],
                            'confirmed_at' => $invoiceData['confirmed_at'],
                        );
                        $updated = SF_Crypto_Pay_Invoice_Service::update_status(
                            $payment->invoice()->id(),
                            (string) $invoiceData['status'],
                            $extra
                        );
                        if (!$updated) {
                            throw new \RuntimeException('Legacy crypto invoice projection could not be persisted.');
                        }
                    } else {
                        if (!$this->creationContext) {
                            throw new \RuntimeException('Legacy crypto invoice does not exist and no creation context was supplied.');
                        }
                        if (class_exists('SF_Crypto_Pay_Order_Guard')) {
                            $eligible = SF_Crypto_Pay_Order_Guard::validate_workspace_order($order, false);
                            if (is_wp_error($eligible)) {
                                throw new \RuntimeException($eligible->get_error_code() . ': ' . $eligible->get_error_message());
                            }
                        }
                        global $wpdb;
                        $table = $wpdb->prefix . 'sf_crypto_invoices';
                        $invoice = $payment->invoice();
                        $inserted = $wpdb->insert($table, array(
                            'invoice_id' => $invoice->id(),
                            'order_id' => $orderId,
                            'chain_code' => $invoice->chainCode(),
                            'token_code' => $invoice->tokenCode(),
                            'fiat_currency' => $invoice->fiatCurrency(),
                            'fiat_amount' => $invoice->fiatAmount(),
                            'expected_amount_decimal' => $invoice->expectedAmount()->decimal(),
                            'expected_amount_raw' => $invoice->expectedAmount()->raw(),
                            'paid_amount_decimal' => '0',
                            'paid_amount_raw' => '0',
                            'receiver_address' => $invoice->receiverAddress(),
                            'status' => $invoice->status(),
                            'expires_at' => isset($this->creationContext['expires_at']) ? $this->creationContext['expires_at'] : null,
                            'tx_hash' => null,
                            'paid_at' => null,
                            'confirmed_at' => null,
                            'customer_email' => isset($this->creationContext['customer_email']) ? $this->creationContext['customer_email'] : null,
                            'created_at' => current_time('mysql'),
                            'updated_at' => current_time('mysql'),
                        ));
                        if (false === $inserted) {
                            $raced = SF_Crypto_Pay_Invoice_Service::get_current_invoice($orderId);
                            if (!$raced || !SF_Crypto_Pay_Invoice_Service::is_reusable_status($raced->status)) {
                                throw new \RuntimeException('Legacy crypto invoice could not be created.');
                            }
                            return;
                        }
                    }

                    foreach ($projection['order_meta'] as $key => $value) {
                        if ('_sf_crypto_reject_code' === $key && '' === (string) $value) {
                            $order->delete_meta_data($key);
                            continue;
                        }
                        $order->update_meta_data($key, $value);
                    }
                    $order->save();
                }
            };
        }

        /** @return \CryptoPaymentCore\Contracts\TransactionRepository */
        private static function transaction_repository() {
            return new class implements \CryptoPaymentCore\Contracts\TransactionRepository {
                public function findByChainAndHash(string $chainCode, string $hash): ?\CryptoPaymentCore\Domain\Transaction\Transaction {
                    $hash = strtolower(trim($hash));
                    $ledger = $this->findLedgerTransaction($chainCode, $hash);
                    if ($ledger !== null) {
                        return $ledger;
                    }

                    // Compatibility safety net: older/interrupted V0.3.0 writes
                    // may carry a transaction reference on the invoice before a
                    // matching transaction-ledger row exists.
                    if (function_exists('sf_crypto_pay_duplicate_context')) {
                        $duplicate = sf_crypto_pay_duplicate_context($hash, 0);
                        if (!empty($duplicate['found']) && 'invoice' === (string) ($duplicate['source'] ?? '')) {
                            $invoice = SF_Crypto_Pay_Invoice_Service::get_invoice((string) ($duplicate['invoice_id'] ?? ''), (int) ($duplicate['order_id'] ?? 0));
                            if ($invoice) {
                                $blogId = function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 1;
                                $amountRaw = !empty($invoice->paid_amount_raw) ? (string) $invoice->paid_amount_raw : (string) $invoice->expected_amount_raw;
                                return new \CryptoPaymentCore\Domain\Transaction\Transaction(
                                    'woo:' . $blogId . ':' . (int) $invoice->order_id,
                                    (string) $invoice->invoice_id,
                                    (string) $invoice->chain_code,
                                    $hash,
                                    new \CryptoPaymentCore\Domain\Payment\TokenAmount((string) $invoice->token_code, $amountRaw, 6),
                                    '',
                                    (string) $invoice->receiver_address,
                                    null,
                                    null,
                                    array('legacy_invoice_reference' => true),
                                    self::dateOrNow(isset($invoice->created_at) ? (string) $invoice->created_at : '')
                                );
                            }
                        }
                    }

                    return null;
                }

                public function claim(\CryptoPaymentCore\Domain\Transaction\Transaction $transaction): void {
                    global $wpdb;
                    $existing = $this->findLedgerTransaction($transaction->chainCode(), $transaction->hash());
                    if ($existing !== null) {
                        if (!hash_equals($existing->paymentId(), $transaction->paymentId())) {
                            throw new \CryptoPaymentCore\Domain\Exception\TransactionConflict('Transaction is already claimed by another payment.');
                        }
                        return;
                    }

                    $orderId = SF_Crypto_Pay_Core_Application::order_id_from_reference($transaction->paymentId());
                    if (function_exists('sf_crypto_pay_duplicate_context')) {
                        $duplicate = sf_crypto_pay_duplicate_context($transaction->hash(), $orderId);
                        if (!empty($duplicate['found'])) {
                            throw new \CryptoPaymentCore\Domain\Exception\TransactionConflict('Transaction is already referenced by another payment.');
                        }
                    }

                    $blockTime = $transaction->blockTime();
                    $createdAt = $transaction->createdAt();
                    $table = $wpdb->prefix . 'sf_crypto_transactions';
                    $inserted = $wpdb->insert($table, array(
                        'invoice_id' => $transaction->invoiceId(),
                        'order_id' => $orderId ?: null,
                        'chain_code' => $transaction->chainCode(),
                        'token_code' => $transaction->tokenCode(),
                        'tx_hash' => strtolower($transaction->hash()),
                        'from_address' => $transaction->fromAddress(),
                        'to_address' => $transaction->toAddress(),
                        'amount_decimal' => $transaction->amount()->decimal(),
                        'amount_raw' => $transaction->amount()->raw(),
                        'block_number' => $transaction->blockNumber(),
                        'block_timestamp' => $blockTime ? $blockTime->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s') : null,
                        'confirmations' => null,
                        'status' => 'verified',
                        'raw_response' => wp_json_encode($transaction->providerPayload()),
                        'created_at' => $createdAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
                        'updated_at' => current_time('mysql'),
                    ));
                    if (false !== $inserted) {
                        return;
                    }

                    $raced = $this->findLedgerTransaction($transaction->chainCode(), $transaction->hash());
                    if ($raced !== null && !hash_equals($raced->paymentId(), $transaction->paymentId())) {
                        throw new \CryptoPaymentCore\Domain\Exception\TransactionConflict('Transaction was concurrently claimed by another payment.');
                    }
                    if ($raced !== null) {
                        return;
                    }
                    throw new \RuntimeException('Verified transaction could not be persisted.');
                }

                private function findLedgerTransaction($chainCode, $hash) {
                    global $wpdb;
                    $table = $wpdb->prefix . 'sf_crypto_transactions';
                    $row = $wpdb->get_row($wpdb->prepare(
                        "SELECT * FROM {$table} WHERE chain_code = %s AND tx_hash = %s LIMIT 1",
                        (string) $chainCode,
                        strtolower((string) $hash)
                    ));
                    return $row ? $this->rowToTransaction($row) : null;
                }

                private function rowToTransaction($row): \CryptoPaymentCore\Domain\Transaction\Transaction {
                    $blogId = function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 1;
                    $orderId = isset($row->order_id) ? (int) $row->order_id : 0;
                    $amountRaw = isset($row->amount_raw) && '' !== (string) $row->amount_raw ? (string) $row->amount_raw : '0';
                    return new \CryptoPaymentCore\Domain\Transaction\Transaction(
                        'woo:' . $blogId . ':' . $orderId,
                        isset($row->invoice_id) ? (string) $row->invoice_id : 'legacy_unknown',
                        (string) $row->chain_code,
                        strtolower((string) $row->tx_hash),
                        new \CryptoPaymentCore\Domain\Payment\TokenAmount(isset($row->token_code) ? (string) $row->token_code : 'USDT', $amountRaw, 6),
                        isset($row->from_address) ? (string) $row->from_address : '',
                        isset($row->to_address) ? (string) $row->to_address : '',
                        isset($row->block_number) && null !== $row->block_number ? (int) $row->block_number : null,
                        isset($row->block_timestamp) ? self::dateOrNull((string) $row->block_timestamp) : null,
                        isset($row->raw_response) ? self::decodePayload($row->raw_response) : array(),
                        isset($row->created_at) ? self::dateOrNow((string) $row->created_at) : self::dateOrNow('')
                    );
                }

                private static function decodePayload($value) {
                    if (is_array($value)) {
                        return $value;
                    }
                    $decoded = json_decode((string) $value, true);
                    return is_array($decoded) ? $decoded : array();
                }

                private static function dateOrNull($value) {
                    $value = trim((string) $value);
                    if ('' === $value) {
                        return null;
                    }
                    try {
                        return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
                    } catch (\Throwable $e) {
                        return null;
                    }
                }

                private static function dateOrNow($value) {
                    $date = self::dateOrNull($value);
                    return $date ?: new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
                }
            };
        }

        /** @return \CryptoPaymentCore\Contracts\LockManager */
        private static function lock_manager() {
            return new class implements \CryptoPaymentCore\Contracts\LockManager {
                public function synchronized(string $scope, callable $callback) {
                    if (!class_exists('SF_Crypto_Pay_Order_Lock')) {
                        throw new \RuntimeException('WooCommerce payment lock is unavailable.');
                    }
                    $orderId = SF_Crypto_Pay_Core_Application::order_id_from_reference((string) preg_replace('/^(?:payment:|external:)/', '', $scope));
                    if (!$orderId) {
                        throw new \RuntimeException('Core lock scope could not be mapped to a WooCommerce order.');
                    }
                    $result = SF_Crypto_Pay_Order_Lock::with_lock($orderId, $callback, 5);
                    if (is_wp_error($result)) {
                        throw new \RuntimeException($result->get_error_code() . ': ' . $result->get_error_message());
                    }
                    return $result;
                }
            };
        }

        /** @return \CryptoPaymentCore\Contracts\Clock */
        private static function clock() {
            return new class implements \CryptoPaymentCore\Contracts\Clock {
                public function now(): \DateTimeImmutable {
                    $value = function_exists('current_time') ? current_time('mysql', true) : gmdate('Y-m-d H:i:s');
                    return new \DateTimeImmutable((string) $value, new \DateTimeZone('UTC'));
                }
            };
        }

        /** @return \CryptoPaymentCore\Contracts\EventPublisher */
        private static function event_publisher() {
            return new class implements \CryptoPaymentCore\Contracts\EventPublisher {
                public function publish(\CryptoPaymentCore\Domain\Event\DomainEvent $event): void {
                    if (!function_exists('sf_crypto_pay_log')) {
                        return;
                    }
                    $paymentId = isset($event->payload['payment_id']) ? (string) $event->payload['payment_id'] : '';
                    $orderId = SF_Crypto_Pay_Core_Application::order_id_from_reference($paymentId);
                    $invoiceId = isset($event->payload['invoice_id']) ? (string) $event->payload['invoice_id'] : null;
                    sf_crypto_pay_log($invoiceId, $orderId ?: null, 'core_' . sanitize_key(str_replace('.', '_', $event->name)), wp_json_encode($event->payload));
                }
            };
        }

        /** @return \CryptoPaymentCore\Contracts\VerifierRegistry */
        private static function verifier_registry() {
            return new class implements \CryptoPaymentCore\Contracts\VerifierRegistry {
                public function forAsset(string $chainCode, string $tokenCode): \CryptoPaymentCore\Chain\ChainVerifier {
                    $verifier = SF_Crypto_Pay_Core_Bridge::create_chain_verifier($chainCode, $tokenCode);
                    if (!$verifier instanceof \CryptoPaymentCore\Chain\ChainVerifier) {
                        throw new \RuntimeException('No Core verifier is available for ' . $chainCode . '/' . $tokenCode . '.');
                    }
                    return $verifier;
                }
            };
        }
    }
}
