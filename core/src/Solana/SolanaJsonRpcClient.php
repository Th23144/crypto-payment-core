<?php
namespace CryptoPaymentCore\Solana;

use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Http\HttpClientException;

final class SolanaJsonRpcClient {
    public function __construct(
        private readonly HttpClient $http,
        private readonly string $rpcUrl
    ) {}

    public function call(string $method, array $params): mixed {
        $response = $this->http->postJson($this->rpcUrl, array(
            'jsonrpc'=>'2.0',
            'id'=>1,
            'method'=>$method,
            'params'=>$params,
        ), array('Accept'=>'application/json'), 20);

        if ($response->statusCode < 200 || $response->statusCode >= 300) {
            throw new HttpClientException('Solana RPC HTTP error.');
        }

        $decoded = json_decode($response->body, true);
        if (!is_array($decoded) || array_key_exists('error', $decoded) || !array_key_exists('result', $decoded)) {
            throw new \RuntimeException('Invalid Solana JSON-RPC response.');
        }
        return $decoded['result'];
    }
}
