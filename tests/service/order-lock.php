<?php
require_once dirname(__DIR__) . '/regression/bootstrap.php';

if (!function_exists('get_current_blog_id')) {
    function get_current_blog_id() { return 1; }
}

final class LockWpdbStub {
    public string $prefix = 'wp_';
    public array $getVarQueue = array();
    public array $queries = array();

    public function prepare($query, ...$args) {
        return array('query' => $query, 'args' => $args);
    }

    public function get_var($prepared) {
        $this->queries[] = $prepared;
        return array_shift($this->getVarQueue);
    }
}

final class LockSuite {
    private int $passed = 0;
    private int $failed = 0;
    public function run(string $name, callable $fn): void {
        try { $fn($this); $this->passed++; echo "PASS  {$name}\n"; }
        catch (Throwable $e) { $this->failed++; echo "FAIL  {$name}\n      {$e->getMessage()}\n"; }
    }
    public function same($expected, $actual): void { if ($expected !== $actual) throw new RuntimeException('expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)); }
    public function true($value): void { $this->same(true, $value); }
    public function finish(): int { echo "\n{$this->passed} passed, {$this->failed} failed\n"; return $this->failed ? 1 : 0; }
}

$s = new LockSuite();
$s->run('lock key is deterministic and order scoped', function ($t) {
    $a = SF_Crypto_Pay_Order_Lock::key(123);
    $b = SF_Crypto_Pay_Order_Lock::key(123);
    $c = SF_Crypto_Pay_Order_Lock::key(124);
    $t->same($a, $b);
    $t->true($a !== $c);
    $t->true(str_starts_with($a, 'sfcp:'));
});
$s->run('with_lock acquires, executes, and releases', function ($t) {
    global $wpdb;
    $wpdb = new LockWpdbStub();
    $wpdb->getVarQueue = array('1', '1');
    $ran = false;
    $result = SF_Crypto_Pay_Order_Lock::with_lock(200, function () use (&$ran) { $ran = true; return 'done'; });
    $t->true($ran);
    $t->same('done', $result);
    $t->same(2, count($wpdb->queries));
    $t->true(str_contains($wpdb->queries[0]['query'], 'GET_LOCK'));
    $t->true(str_contains($wpdb->queries[1]['query'], 'RELEASE_LOCK'));
});
$s->run('with_lock releases even when callback throws', function ($t) {
    global $wpdb;
    $wpdb = new LockWpdbStub();
    $wpdb->getVarQueue = array('1', '1');
    try {
        SF_Crypto_Pay_Order_Lock::with_lock(201, function () { throw new RuntimeException('boom'); });
        throw new RuntimeException('exception was not propagated');
    } catch (RuntimeException $e) {
        $t->same('boom', $e->getMessage());
    }
    $t->same(2, count($wpdb->queries));
    $t->true(str_contains($wpdb->queries[1]['query'], 'RELEASE_LOCK'));
});
$s->run('busy advisory lock fails without executing callback', function ($t) {
    global $wpdb;
    $wpdb = new LockWpdbStub();
    $wpdb->getVarQueue = array('0');
    $ran = false;
    $result = SF_Crypto_Pay_Order_Lock::with_lock(202, function () use (&$ran) { $ran = true; });
    $t->same(false, $ran);
    $t->true(is_wp_error($result));
    $t->same('sf_crypto_lock_busy', $result->get_error_code());
    $t->same(1, count($wpdb->queries));
});

$s->run('same-request nested lock is re-entrant', function ($t) {
    global $wpdb;
    $wpdb = new LockWpdbStub();
    $wpdb->getVarQueue = array('1', '1');
    $innerRan = false;
    $result = SF_Crypto_Pay_Order_Lock::with_lock(203, function () use (&$innerRan) {
        return SF_Crypto_Pay_Order_Lock::with_lock(203, function () use (&$innerRan) {
            $innerRan = true;
            return 'nested';
        });
    });
    $t->true($innerRan);
    $t->same('nested', $result);
    $t->same(2, count($wpdb->queries));
    $t->true(str_contains($wpdb->queries[0]['query'], 'GET_LOCK'));
    $t->true(str_contains($wpdb->queries[1]['query'], 'RELEASE_LOCK'));
});
$s->run('unsupported advisory lock falls back to atomic option lock', function ($t) {
    global $wpdb;
    $wpdb = new LockWpdbStub();
    $wpdb->getVarQueue = array(null);
    $GLOBALS['sf_test_options'] = array();
    $ran = false;
    $result = SF_Crypto_Pay_Order_Lock::with_lock(204, function () use (&$ran) {
        $ran = true;
        return 'fallback';
    });
    $t->true($ran);
    $t->same('fallback', $result);
    $t->same(1, count($wpdb->queries));
    $t->same(array(), $GLOBALS['sf_test_options']);
});

$s->run('portable option lock can be reacquired sequentially', function ($t) {
    global $wpdb;
    $wpdb = new LockWpdbStub();
    $wpdb->getVarQueue = array(null, null);
    $GLOBALS['sf_test_options'] = array();
    $first = SF_Crypto_Pay_Order_Lock::with_lock(205, function () { return 'first'; });
    $second = SF_Crypto_Pay_Order_Lock::with_lock(205, function () { return 'second'; });
    $t->same('first', $first);
    $t->same('second', $second);
    $t->same(array(), $GLOBALS['sf_test_options']);
});

exit($s->finish());
