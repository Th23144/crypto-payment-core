<?php
namespace CryptoPaymentCore\Contracts;

/**
 * Settlement lock whose synchronized callback MUST run inside a real atomic
 * database transaction covering payment, transaction and durable outbox.
 * A generic mutex alone does not satisfy this contract.
 */
interface AtomicSettlementLockManager extends LockManager {}
