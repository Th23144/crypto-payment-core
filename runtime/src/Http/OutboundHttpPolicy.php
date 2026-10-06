<?php
namespace CryptoPaymentRuntime\Http;

final class OutboundHttpPolicy {
    public static function assertUrl(string $url,string $label='Outbound URL'):void {
        if($url===''||strlen($url)>4096) {
            throw new \InvalidArgumentException($label.' must be a non-empty HTTP(S) URL no longer than 4096 bytes.');
        }
        if(preg_match('/[\x00-\x20\x7f]/',$url)) {
            throw new \InvalidArgumentException($label.' must not contain control characters or whitespace.');
        }
        $parts=parse_url($url);
        if(!is_array($parts)) {
            throw new \InvalidArgumentException($label.' is invalid.');
        }
        $scheme=strtolower((string)($parts['scheme']??''));
        if($scheme!=='http'&&$scheme!=='https') {
            throw new \InvalidArgumentException($label.' must use http or https.');
        }
        $host=(string)($parts['host']??'');
        if($host===''||strlen($host)>253) {
            throw new \InvalidArgumentException($label.' must include a valid host.');
        }
        if(isset($parts['port'])&&((int)$parts['port']<1||(int)$parts['port']>65535)) {
            throw new \InvalidArgumentException($label.' contains an invalid port.');
        }
    }

    public static function assertHeaders(array $headers):void {
        foreach($headers as $name=>$value) {
            $name=(string)$name;$value=(string)$value;
            if(!preg_match('/^[A-Za-z0-9!#$%&*+.^_|~-]+$/',$name)) {
                throw new \InvalidArgumentException('Outbound HTTP header name is invalid.');
            }
            if(strlen($value)>8192||preg_match('/[\r\n\x00]/',$value)) {
                throw new \InvalidArgumentException('Outbound HTTP header value is invalid.');
            }
        }
    }

    public static function streamHttpOptions(
        string $method,
        string $body,
        array $headers,
        int $timeoutSeconds
    ):array {
        self::assertHeaders($headers);
        if($timeoutSeconds<1||$timeoutSeconds>120) {
            throw new \InvalidArgumentException('Outbound HTTP timeout must be between 1 and 120 seconds.');
        }
        $lines=[];
        foreach($headers as $name=>$value)$lines[]=(string)$name.': '.(string)$value;
        return [
            'method'=>$method,
            'header'=>implode("\r\n",$lines),
            'content'=>$body,
            'timeout'=>$timeoutSeconds,
            'ignore_errors'=>true,
            'follow_location'=>0,
            'max_redirects'=>0,
        ];
    }
}
