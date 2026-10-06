<?php
require_once dirname(__DIR__).'/autoload.php';

use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Http\OutboundHttpPolicy;
use CryptoPaymentRuntime\Http\RequestId;

final class SecuritySuite {
    private int $p=0,$f=0;
    public function run(string $n,callable $fn):void{try{$fn($this);$this->p++;echo "PASS  $n\n";}catch(Throwable $e){$this->f++;echo "FAIL  $n\n      {$e->getMessage()}\n";}}
    public function same(mixed $e,mixed $a):void{if($e!==$a)throw new RuntimeException('expected '.var_export($e,true).', got '.var_export($a,true));}
    public function true(bool $v):void{$this->same(true,$v);}
    public function finish():int{echo "\n{$this->p} passed, {$this->f} failed\n";return $this->f?1:0;}
}
function safeConfig(string $webhookUrl=''):RuntimeConfig {
    return new RuntimeConfig(
        '/tmp/security.sqlite','/tmp/security-locks',
        '0123456789abcdef0123456789abcdef',false,
        'https://api.trongrid.io','','TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t',
        $webhookUrl,
        $webhookUrl!==''?'abcdef0123456789abcdef0123456789':''
    );
}

$s=new SecuritySuite();

$s->run('outbound policy allows explicit HTTP and HTTPS including self-hosted service names',function($t){
    OutboundHttpPolicy::assertUrl('https://api.example.com/v1?q=x');
    OutboundHttpPolicy::assertUrl('http://bitcoin:8332/');
    OutboundHttpPolicy::assertUrl('http://127.0.0.1:8080/hook');
    $t->true(true);
});

$s->run('outbound policy rejects non-HTTP wrappers malformed targets and control characters',function($t){
    foreach([
        'file:///etc/passwd',
        'ftp://example.com/file',
        'data:text/plain,secret',
        'http:///missing-host',
        "https://example.com/ok\r\nX-Test: injected",
        '',
    ] as $url){
        $thrown=false;
        try{OutboundHttpPolicy::assertUrl($url);}catch(InvalidArgumentException){$thrown=true;}
        $t->true($thrown);
    }
});

$s->run('outbound policy rejects CRLF header injection and invalid header names',function($t){
    foreach([
        ['X-Test'=>"ok\r\nX-Injected: yes"],
        ["Bad Header"=>'value'],
        ['X-Test'=>str_repeat('a',8193)],
    ] as $headers){
        $thrown=false;
        try{OutboundHttpPolicy::assertHeaders($headers);}catch(InvalidArgumentException){$thrown=true;}
        $t->true($thrown);
    }
});

$s->run('stream HTTP options explicitly disable redirects',function($t){
    $o=OutboundHttpPolicy::streamHttpOptions('GET','',['Accept'=>'application/json'],5);
    $t->same(0,$o['follow_location']);
    $t->same(0,$o['max_redirects']);
    $t->same(true,$o['ignore_errors']);
});

$s->run('request id preserves bounded safe ids and replaces hostile ids',function($t){
    $t->same('merchant.req-1:abc',RequestId::fromIncoming('merchant.req-1:abc'));
    foreach([
        "bad\r\nX-Test: injected",
        str_repeat('a',129),
        ' contains-space ',
        '',
    ] as $incoming){
        $id=RequestId::fromIncoming($incoming);
        $t->true((bool)preg_match('/^[a-f0-9]{32}$/',$id));
        $t->same(false,$id===$incoming);
    }
});

$s->run('runtime config rejects dangerous webhook schemes before dispatch',function($t){
    foreach(['file:///tmp/hook','ftp://example.com/hook',"http://example.com/hook\nX: y"] as $url){
        $thrown=false;
        try{safeConfig($url)->assertSafe();}catch(RuntimeException){$thrown=true;}
        $t->true($thrown);
    }
    safeConfig('http://webhook-receiver:8081/hook')->assertSafe();
    $t->true(true);
});

exit($s->finish());
