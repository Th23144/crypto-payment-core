<?php
namespace CryptoPaymentRuntime\Http;

final class RequestId {
    public static function fromIncoming(?string $value):string {
        $value=trim((string)$value);
        if(
            $value!==''
            && strlen($value)<=128
            && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]*$/',$value)===1
        ) {
            return $value;
        }
        return bin2hex(random_bytes(16));
    }
}
