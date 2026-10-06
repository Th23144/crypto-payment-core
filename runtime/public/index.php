<?php
require_once dirname(__DIR__) . '/autoload.php';

use CryptoPaymentRuntime\Api\Request;
use CryptoPaymentRuntime\Bootstrap;
use CryptoPaymentRuntime\Http\RequestId;

$start=microtime(true);
$requestId=RequestId::fromIncoming($_SERVER['HTTP_X_REQUEST_ID'] ?? null);
$headers=function_exists('getallheaders') ? getallheaders() : [];
$method=$_SERVER['REQUEST_METHOD'] ?? 'GET';
$path=parse_url($_SERVER['REQUEST_URI'] ?? '/',PHP_URL_PATH) ?: '/';
$status=500;
try {
    $request=new Request($method,$path,$headers ?: [],file_get_contents('php://input') ?: '');
    $response=Bootstrap::application()->handle($request);
    $status=$response->status;
    http_response_code($status);
    foreach($response->headers as $k=>$v) header($k.': '.$v);
    header('X-Request-ID: '.$requestId);
    if(is_string($response->body)) {
        echo $response->body;
    } else {
        echo json_encode($response->body,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
    }
} catch (Throwable $e) {
    $status=$path==='/ready' ? 503 : 500;
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Request-ID: '.$requestId);
    echo json_encode(['error'=>['code'=>$path==='/ready'?'not_ready':'bootstrap_error','message'=>$path==='/ready'?'Service is not ready.':'Service bootstrap failed.']],JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT);
}
$logPath=preg_replace_callback(
    '#^/(public/checkout-sessions|checkout)/[A-Za-z0-9_-]+$#',
    static fn(array $m):string => '/'.$m[1].'/<redacted>',
    $path
) ?? $path;
error_log(json_encode([
    'ts'=>gmdate('c'),'level'=>'info','event'=>'http.request','request_id'=>$requestId,
    'method'=>$method,'path'=>$logPath,'status'=>$status,'duration_ms'=>(int)round((microtime(true)-$start)*1000)
],JSON_UNESCAPED_SLASHES));
