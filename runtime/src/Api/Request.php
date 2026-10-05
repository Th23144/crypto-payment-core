<?php
namespace CryptoPaymentRuntime\Api;

final class Request {
    /** @param array<string,string> $headers */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $headers,
        public readonly string $body
    ) {}

    public function header(string $name): string {
        $needle = strtolower($name);
        foreach ($this->headers as $k=>$v) if (strtolower($k)===$needle) return trim((string)$v);
        return '';
    }

    public function json(): array {
        try { $data=json_decode($this->body, true, 64, JSON_THROW_ON_ERROR); }
        catch (\JsonException $e) { throw new ApiException(400,'invalid_json','Request body must be valid JSON.'); }
        if (!is_array($data) || array_is_list($data)) throw new ApiException(400,'invalid_json','Request body must be a JSON object.');
        return $data;
    }
}
