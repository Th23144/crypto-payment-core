<?php
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
header('Content-Type: application/json; charset=utf-8');

if ($path === '/health') {
    http_response_code(200);
    echo json_encode(['ok' => true], JSON_UNESCAPED_SLASHES);
    return;
}
if ($path === '/redirect-health') {
    header('Location: /health', true, 302);
    echo json_encode(['redirect' => true], JSON_UNESCAPED_SLASHES);
    return;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && preg_match('#^/v1/transactions/([a-fA-F0-9]{64})/events$#', $path)) {
    http_response_code(200);
    echo json_encode([
        'data' => [[
            'event_name' => 'Transfer',
            'contract_address' => '41a614f803b6fd780986a42c78ec9c7f77e6ded13c',
            'result' => [
                'from' => '411111111111111111111111111111111111111111',
                'to' => '412222222222222222222222222222222222222222',
                'value' => '12500000',
            ],
            'block_number' => 76543210,
            'block_timestamp' => (int) floor(microtime(true) * 1000),
        ]],
    ], JSON_UNESCAPED_SLASHES);
    return;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $path === '/wallet/gettransactioninfobyid') {
    $input = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
    http_response_code(200);
    echo json_encode([
        'id' => (string) ($input['value'] ?? ''),
        'blockNumber' => 76543210,
        'blockTimeStamp' => (int) floor(microtime(true) * 1000),
        'receipt' => ['result' => 'SUCCESS'],
        'log' => [],
    ], JSON_UNESCAPED_SLASHES);
    return;
}

http_response_code(404);
echo json_encode(['error' => 'not_found'], JSON_UNESCAPED_SLASHES);
