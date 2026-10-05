<?php
namespace CryptoPaymentRuntime\Api;

final class Response {
    public function __construct(public readonly int $status, public readonly array $body, public readonly array $headers = []) {}
    public static function json(int $status, array $body): self { return new self($status,$body,['Content-Type'=>'application/json; charset=utf-8']); }
}
