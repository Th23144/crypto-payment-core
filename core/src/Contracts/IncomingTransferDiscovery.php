<?php
namespace CryptoPaymentCore\Contracts;

use CryptoPaymentCore\Chain\IncomingTransferScan;
use CryptoPaymentCore\Chain\IncomingTransferPage;

/** Read-only provider history discovery, never invoice matching or settlement. */
interface IncomingTransferDiscovery {
    public function scan(IncomingTransferScan $query): IncomingTransferPage;
}
