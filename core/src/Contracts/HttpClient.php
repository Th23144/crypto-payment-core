<?php
namespace CryptoPaymentCore\Contracts;

use CryptoPaymentCore\Http\HttpResponse;

interface HttpClient {
    public function get(string $url, array $headers = array(), int $timeoutSeconds = 20): HttpResponse;
    public function postJson(string $url, array $payload, array $headers = array(), int $timeoutSeconds = 20): HttpResponse;
}
