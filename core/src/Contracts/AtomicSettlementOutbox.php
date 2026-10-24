<?php
namespace CryptoPaymentCore\Contracts;

/**
 * Append domain events to the SAME database transaction as the invoice and
 * tx claim. MUST NOT dispatch HTTP/webhooks from within the callback.
 */
interface AtomicSettlementOutbox extends EventPublisher {}
