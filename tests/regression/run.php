<?php
require_once __DIR__ . '/bootstrap.php';

final class RegressionSuite {
    private int $passed = 0;
    private int $failed = 0;
    private array $failures = array();

    public function run(string $name, callable $test): void {
        sf_test_reset_environment();
        try {
            $test($this);
            $this->passed++;
            echo "PASS  {$name}\n";
        } catch (Throwable $e) {
            $this->failed++;
            $this->failures[] = $name . ': ' . $e->getMessage();
            echo "FAIL  {$name}\n";
            echo "      {$e->getMessage()}\n";
        }
    }

    public function same($expected, $actual, string $message = ''): void {
        if ($expected !== $actual) {
            $prefix = $message !== '' ? $message . ' — ' : '';
            throw new RuntimeException($prefix . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
        }
    }

    public function true($actual, string $message = ''): void {
        if ($actual !== true) {
            throw new RuntimeException(($message !== '' ? $message . ' — ' : '') . 'expected true, got ' . var_export($actual, true));
        }
    }

    public function contains(string $needle, string $haystack, string $message = ''): void {
        if (strpos($haystack, $needle) === false) {
            throw new RuntimeException(($message !== '' ? $message . ' — ' : '') . 'expected string to contain ' . var_export($needle, true));
        }
    }

    public function finish(): int {
        echo "\n{$this->passed} passed, {$this->failed} failed\n";
        if ($this->failures) {
            echo "\nFailures:\n- " . implode("\n- ", $this->failures) . "\n";
        }
        return $this->failed === 0 ? 0 : 1;
    }
}

function make_event(array $overrides = array()): array {
    $base = array(
        'event_name' => 'Transfer',
        'contract_address' => '41a614f803b6fd780986a42c78ec9c7f77e6ded13c',
        'result' => array(
            'from' => '411111111111111111111111111111111111111111',
            'to' => '412222222222222222222222222222222222222222',
            'value' => '12500000',
        ),
        'block_number' => 76543210,
        'block_timestamp' => 1789920000000,
    );
    foreach ($overrides as $key => $value) {
        if ($key === 'result' && is_array($value)) {
            $base['result'] = array_merge($base['result'], $value);
        } else {
            $base[$key] = $value;
        }
    }
    return $base;
}

function queue_events(array $events, int $status = 200): void {
    $GLOBALS['sf_test_remote_get_queue'][] = sf_test_http_json(array('data' => $events), $status);
}

function queue_empty_events(): void {
    $GLOBALS['sf_test_remote_get_queue'][] = sf_test_http_json(array('data' => array()));
}

function make_txinfo_log(string $toHex40 = '2222222222222222222222222222222222222222', string $contractHex = 'a614f803b6fd780986a42c78ec9c7f77e6ded13c', string $amountHex = 'bebc20'): array {
    return array(
        'address' => $contractHex,
        'topics' => array(
            'ddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef',
            str_repeat('0', 24) . '1111111111111111111111111111111111111111',
            str_repeat('0', 24) . $toHex40,
        ),
        'data' => str_pad($amountHex, 64, '0', STR_PAD_LEFT),
    );
}

$s = new RegressionSuite();

$s->run('mainnet USDT contract Base58 normalizes to locked hex', function ($t) {
    $t->same('41a614f803b6fd780986a42c78ec9c7f77e6ded13c', sf_crypto_pay_normalize_tron_address_to_hex('TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t'));
});

$s->run('TRON address codec round-trips a 21-byte address', function ($t) {
    $hex = '412222222222222222222222222222222222222222';
    $base58 = sf_crypto_pay_hex_to_base58check($hex);
    $t->true($base58 !== '');
    $t->same($hex, sf_crypto_pay_normalize_tron_address_to_hex($base58));
});

$s->run('invalid Base58 checksum is rejected', function ($t) {
    $t->same('', sf_crypto_pay_normalize_tron_address_to_hex('TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6x'));
});

$s->run('20-byte EVM-style hex is normalized with TRON 41 prefix', function ($t) {
    $t->same('412222222222222222222222222222222222222222', sf_crypto_pay_normalize_tron_address_to_hex('2222222222222222222222222222222222222222'));
});

$s->run('USDT raw amount formatting preserves six decimals', function ($t) {
    $t->same('12.500000', sf_crypto_pay_raw_usdt_to_decimal('12500000'));
    $t->same('0.000001', sf_crypto_pay_raw_usdt_to_decimal('1'));
    $t->same('0.000000', sf_crypto_pay_raw_usdt_to_decimal('0'));
});

$s->run('integer string comparison is safe above native integer range', function ($t) {
    $t->same(1, sf_crypto_pay_compare_integer_strings('18446744073709551616000001', '18446744073709551616000000'));
    $t->same(-1, sf_crypto_pay_compare_integer_strings('9999999999999999999999999', '10000000000000000000000000'));
    $t->same(0, sf_crypto_pay_compare_integer_strings('00042', '42'));
});

$s->run('hex-to-decimal conversion supports 256-bit-sized values', function ($t) {
    $t->same('340282366920938463463374607431768211455', sf_crypto_pay_hex_to_decimal_string('ffffffffffffffffffffffffffffffff'));
});

$s->run('network mode rejects unknown values and falls back to mainnet', function ($t) {
    $t->same('mainnet', sf_crypto_pay_get_tron_network_mode(array('tron_network_mode' => 'evil-net')));
    $t->same('TRON', sf_crypto_pay_get_tron_chain_code('mainnet'));
    $t->same('TRON_NILE', sf_crypto_pay_get_tron_chain_code('nile'));
});

$s->run('confirmed matching TRC20 event verifies successfully', function ($t) {
    queue_events(array(make_event()));
    $result = sf_crypto_pay_verify_tron_usdt_payment(str_repeat('a', 64), '412222222222222222222222222222222222222222', '12500000', '2026-09-20 00:00:00');
    $t->true($result['ok']);
    $t->same('12500000', $result['amount_raw']);
    $t->same(76543210, $result['block_number']);
});

$s->run('overpayment is accepted', function ($t) {
    queue_events(array(make_event(array('result' => array('value' => '13000000')))));
    $result = sf_crypto_pay_verify_tron_usdt_payment(str_repeat('b', 64), '412222222222222222222222222222222222222222', '12500000');
    $t->true($result['ok']);
    $t->same('13000000', $result['amount_raw']);
});

$s->run('underpayment is deterministically rejected', function ($t) {
    queue_events(array(make_event(array('result' => array('value' => '12499999')))));
    $result = sf_crypto_pay_verify_tron_usdt_payment(str_repeat('c', 64), '412222222222222222222222222222222222222222', '12500000');
    $t->same(false, $result['ok']);
    $t->same('amount_too_low', $result['code']);
});

$s->run('malformed TronGrid decimal raw amount is rejected without digit stripping', function ($t) {
    foreach (array('-12500000', '1.25e7', '12.500000', '12500000oops', '+12500000', ' 12500000 ') as $value) {
        queue_events(array(make_event(array('result' => array('value' => $value)))));
        $result = sf_crypto_pay_verify_tron_usdt_payment(str_repeat('c', 64), '412222222222222222222222222222222222222222', '12500000');
        $t->same(false, $result['ok'], 'invalid amount must never confirm');
        $t->same('amount_parse_failed', $result['code'], 'invalid amount must fail closed');
    }
});

$s->run('confirmed TronGrid event lacking a usable block time cannot confirm', function ($t) {
    foreach (array(0, -1, null) as $timestamp) {
        queue_events(array(make_event(array('block_timestamp' => $timestamp))));
        $result = sf_crypto_pay_verify_tron_usdt_payment(str_repeat('c', 64), '412222222222222222222222222222222222222222', '12500000', '2026-09-20 00:00:00');
        $t->same(false, $result['ok']);
        $t->same('block_time_missing', $result['code']);
    }
});

$s->run('wrong token contract is rejected', function ($t) {
    queue_events(array(make_event(array('contract_address' => '413333333333333333333333333333333333333333'))));
    $result = sf_crypto_pay_verify_tron_usdt_payment(str_repeat('d', 64), '412222222222222222222222222222222222222222', '12500000');
    $t->same('wrong_token', $result['code']);
});

$s->run('correct USDT sent to another receiver is rejected', function ($t) {
    queue_events(array(make_event(array('result' => array('to' => '413333333333333333333333333333333333333333')))));
    $result = sf_crypto_pay_verify_tron_usdt_payment(str_repeat('e', 64), '412222222222222222222222222222222222222222', '12500000');
    $t->same('receiver_mismatch', $result['code']);
    $t->contains('detected receiver:', $result['message']);
});

$s->run('non-Transfer event cannot prove payment', function ($t) {
    queue_events(array(make_event(array('event_name' => 'Approval'))));
    $result = sf_crypto_pay_verify_tron_usdt_payment(str_repeat('f', 64), '412222222222222222222222222222222222222222', '12500000');
    $t->same('no_transfer_event', $result['code']);
});

$s->run('transfer older than invoice grace window is rejected', function ($t) {
    $oldMs = strtotime('2026-09-19 23:40:00 UTC') * 1000;
    queue_events(array(make_event(array('block_timestamp' => $oldMs))));
    $result = sf_crypto_pay_verify_tron_usdt_payment(str_repeat('1', 64), '412222222222222222222222222222222222222222', '12500000', '2026-09-20 00:00:00');
    $t->same('old_transaction', $result['code']);
});

$s->run('provider connection error remains retryable provider error', function ($t) {
    $GLOBALS['sf_test_remote_get_queue'][] = new WP_Error('timeout', 'simulated timeout');
    $result = sf_crypto_pay_verify_tron_usdt_payment(str_repeat('2', 64), '412222222222222222222222222222222222222222', '12500000');
    $t->same('tron_api_error', $result['code']);
    $t->contains('simulated timeout', $result['message']);
});

$s->run('non-2xx provider response is rejected as invalid provider response', function ($t) {
    $GLOBALS['sf_test_remote_get_queue'][] = sf_test_http_json(array('error' => 'rate limit'), 429);
    $result = sf_crypto_pay_verify_tron_usdt_payment(str_repeat('3', 64), '412222222222222222222222222222222222222222', '12500000');
    $t->same('tron_api_invalid_response', $result['code']);
});

$s->run('empty event result falls back to transaction-info and can verify', function ($t) {
    queue_empty_events();
    $GLOBALS['sf_test_remote_post_queue'][] = sf_test_http_json(array(
        'id' => str_repeat('4', 64),
        'blockNumber' => 777,
        'blockTimeStamp' => strtotime('2026-09-20 00:10:00 UTC') * 1000,
        'receipt' => array('result' => 'SUCCESS'),
        'log' => array(make_txinfo_log()),
    ));
    $result = sf_crypto_pay_verify_tron_usdt_payment(str_repeat('4', 64), '412222222222222222222222222222222222222222', '12500000', '2026-09-20 00:00:00');
    $t->true($result['ok']);
    $t->same(true, $result['checked']);
    $t->same('12500000', $result['amount_raw']);
});

$s->run('fallback rejects failed on-chain transaction', function ($t) {
    queue_empty_events();
    $GLOBALS['sf_test_remote_post_queue'][] = sf_test_http_json(array(
        'id' => str_repeat('5', 64),
        'receipt' => array('result' => 'REVERT'),
        'log' => array(),
    ));
    $result = sf_crypto_pay_verify_tron_usdt_payment(str_repeat('5', 64), '412222222222222222222222222222222222222222', '12500000');
    $t->same('transaction_failed', $result['code']);
});

$s->run('fallback distinguishes confirmed tx with no token logs', function ($t) {
    queue_empty_events();
    $GLOBALS['sf_test_remote_post_queue'][] = sf_test_http_json(array(
        'id' => str_repeat('6', 64),
        'receipt' => array('result' => 'SUCCESS'),
        'log' => array(),
    ));
    $result = sf_crypto_pay_verify_tron_usdt_payment(str_repeat('6', 64), '412222222222222222222222222222222222222222', '12500000');
    $t->same('tx_found_no_token_logs', $result['code']);
});

$s->run('invalid configured receiver fails before provider I/O', function ($t) {
    $result = sf_crypto_pay_verify_tron_usdt_payment(str_repeat('7', 64), 'not-a-tron-address', '12500000');
    $t->same('config_receiver_invalid', $result['code']);
    $t->same(0, count($GLOBALS['sf_test_remote_get_queue']));
});

exit($s->finish());
