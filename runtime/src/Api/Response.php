<?php
namespace CryptoPaymentRuntime\Api;

final class Response {
    public function __construct(
        public readonly int $status,
        public readonly array|string $body,
        public readonly array $headers = []
    ) {}

    public static function json(int $status, array $body, array $headers=[]): self {
        return new self($status,$body,array_merge(['Content-Type'=>'application/json; charset=utf-8'],$headers));
    }

    public static function html(int $status, string $body, array $headers=[]): self {
        return new self($status,$body,array_merge(['Content-Type'=>'text/html; charset=utf-8'],$headers));
    }
}
