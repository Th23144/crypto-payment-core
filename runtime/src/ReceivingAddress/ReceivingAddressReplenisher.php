<?php
namespace CryptoPaymentRuntime\ReceivingAddress;

interface ReceivingAddressReplenisher {
    /** @return array */
    public function replenish(string $chainCode,string $assetCode,int $count):array;

    /** @return list<array> */
    public function status():array;
}
