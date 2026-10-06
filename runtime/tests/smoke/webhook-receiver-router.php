<?php
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$stateDir = getenv('SMOKE_STATE_DIR') ?: sys_get_temp_dir() . '/cpc-webhook-smoke';
$secret = getenv('SMOKE_WEBHOOK_SECRET') ?: '';
if (!is_dir($stateDir)) {
    mkdir($stateDir, 0700, true);
}
$logFile = $stateDir . '/requests.jsonl';
$failFile = $stateDir . '/failures_remaining';

if ($path === '/health') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true]);
    return;
}

if ($path === '/received') {
    header('Content-Type: application/json; charset=utf-8');
    $rows = [];
    if (is_file($logFile)) {
        foreach (file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $row = json_decode($line, true);
            if (is_array($row)) $rows[] = $row;
        }
    }
    echo json_encode(['requests' => $rows], JSON_UNESCAPED_SLASHES);
    return;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $path === '/redirect-hook') {
    header('Location: /hook', true, 302);
    echo 'redirect';
    return;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $path !== '/hook') {
    http_response_code(404);
    echo 'not found';
    return;
}

$body = file_get_contents('php://input') ?: '';
$headers = function_exists('getallheaders') ? getallheaders() : [];
$normalized = [];
foreach ($headers as $k => $v) $normalized[strtolower((string) $k)] = trim((string) $v);
$timestamp = $normalized['x-cryptopay-timestamp'] ?? '';
$signature = $normalized['x-cryptopay-signature'] ?? '';
$expected = $timestamp !== '' && $secret !== '' ? 'v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret) : '';
$fresh = ctype_digit($timestamp) && abs(time() - (int) $timestamp) <= 300;
$valid = $fresh && $expected !== '' && hash_equals($expected, $signature);
$envelope = json_decode($body, true);
file_put_contents($logFile, json_encode([
    'valid_signature' => $valid,
    'event' => is_array($envelope) ? ($envelope['event'] ?? null) : null,
    'id' => is_array($envelope) ? ($envelope['id'] ?? null) : null,
    'body_sha256' => hash('sha256', $body),
], JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);

if (!$valid) {
    http_response_code(401);
    echo 'invalid signature';
    return;
}

$remaining = is_file($failFile) ? max(0, (int) trim((string) file_get_contents($failFile))) : 0;
if ($remaining > 0) {
    file_put_contents($failFile, (string) ($remaining - 1), LOCK_EX);
    http_response_code(500);
    echo 'intentional smoke failure';
    return;
}

http_response_code(204);
