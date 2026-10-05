<?php
namespace CryptoPaymentRuntime\Http;

use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Http\HttpClientException;
use CryptoPaymentCore\Http\HttpResponse;

final class StreamHttpClient implements HttpClient {
    public function get(string $url, array $headers = [], int $timeoutSeconds = 20): HttpResponse {
        return $this->request('GET', $url, null, $headers, $timeoutSeconds);
    }
    public function postJson(string $url, array $payload, array $headers = [], int $timeoutSeconds = 20): HttpResponse {
        $headers['Content-Type'] = $headers['Content-Type'] ?? 'application/json';
        return $this->request('POST', $url, json_encode($payload, JSON_THROW_ON_ERROR), $headers, $timeoutSeconds);
    }
    private function request(string $method, string $url, ?string $body, array $headers, int $timeout): HttpResponse {
        $lines=[]; foreach($headers as $k=>$v) $lines[]=$k.': '.$v;
        $ctx=stream_context_create(['http'=>['method'=>$method,'header'=>implode("\r\n",$lines),'content'=>$body ?? '','timeout'=>$timeout,'ignore_errors'=>true]]);
        $result=@file_get_contents($url,false,$ctx);
        if ($result===false && empty($http_response_header)) throw new HttpClientException('HTTP request failed.');
        $status=0; foreach(($http_response_header ?? []) as $line) if (preg_match('#^HTTP/\S+\s+(\d{3})#',$line,$m)) {$status=(int)$m[1]; break;}
        return new HttpResponse($status, $result===false?'':$result);
    }
}
