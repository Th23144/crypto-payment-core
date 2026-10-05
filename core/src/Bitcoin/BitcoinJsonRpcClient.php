<?php
namespace CryptoPaymentCore\Bitcoin;

use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Http\HttpClientException;

final class BitcoinJsonRpcClient {
    /** @param array{url:string,username:string,password:string} $provider */
    public function __construct(
        private readonly HttpClient $http,
        private readonly array $provider
    ) {}

    public function call(string $method, array $params): mixed {
        $headers = array('Accept'=>'application/json');
        if ($this->provider['username'] !== '' || $this->provider['password'] !== '') {
            $headers['Authorization'] = 'Basic ' . base64_encode($this->provider['username'] . ':' . $this->provider['password']);
        }

        $response = $this->http->postJson($this->provider['url'], array(
            'jsonrpc'=>'1.0',
            'id'=>'crypto-payment-core',
            'method'=>$method,
            'params'=>$params,
        ), $headers, 20);

        if ($response->statusCode < 200 || $response->statusCode >= 300) {
            throw new HttpClientException('Bitcoin RPC HTTP error.');
        }

        $decoded = json_decode($response->body, true);
        if (!is_array($decoded)) throw new \RuntimeException('Invalid Bitcoin JSON-RPC response.');
        if (isset($decoded['error']) && is_array($decoded['error'])) {
            throw new BitcoinRpcException((int) ($decoded['error']['code'] ?? 0), (string) ($decoded['error']['message'] ?? 'Bitcoin RPC error.'));
        }
        if (!array_key_exists('result', $decoded)) throw new \RuntimeException('Bitcoin JSON-RPC result is missing.');
        return $decoded['result'];
    }
}
