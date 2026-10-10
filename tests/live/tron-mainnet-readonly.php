<?php
/**
 * Read-only, evidence-backed TRON mainnet verifier acceptance.
 *
 * Mode discovery (default): read an actual recently confirmed USDT Transfer
 * event from TronGrid's official contract endpoint, then verify that *same*
 * transaction with the production Core verifier against TronGrid, including
 * wrong-receiver, amount-too-high and historical invoice-time negatives.
 *
 * This does NOT create a WooCommerce invoice or cause an actual payment. It
 * proves live-provider response parsing and chain verification only.
 * Optional CPC_TRON_API_KEY is read from the environment, never logged.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/runtime/autoload.php';

use CryptoPaymentCore\Chain\VerificationRequest;
use CryptoPaymentCore\Tron\AddressCodec;
use CryptoPaymentCore\Tron\TronGridUsdtVerifier;
use CryptoPaymentCore\Tron\TronNetworkConfig;
use CryptoPaymentRuntime\Http\StreamHttpClient;

use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Http\HttpResponse;

/**
 * Per-run capture of actual provider responses. First request goes to the
 * live TronGrid endpoint; subsequent verifier assertions consume the EXACT
 * same bytes. This avoids CI IP rate-limits without inventing chain data.
 * Evidence is never reused between CI runs and never persisted.
 */
final class CpcLiveCapturedHttp implements HttpClient {
    private array $responses = [];
    public int $networkRequests = 0;

    public function __construct(private readonly HttpClient $upstream) {}

    public function get(string $url, array $headers = [], int $timeoutSeconds = 20): HttpResponse {
        return $this->once('GET ' . $url, static fn()=> $this->upstream->get($url,$headers,$timeoutSeconds));
    }
    public function postJson(string $url, array $payload, array $headers = [], int $timeoutSeconds = 20): HttpResponse {
        return $this->once('POST ' . $url . ' ' . json_encode($payload,JSON_THROW_ON_ERROR),
            static fn()=> $this->upstream->postJson($url,$payload,$headers,$timeoutSeconds));
    }
    private function once(string $key, callable $fetch): HttpResponse {
        if (array_key_exists($key,$this->responses)) return $this->responses[$key];
        ++$this->networkRequests;
        return $this->responses[$key] = $fetch();
    }
}

const CPC_MAINNET_TRONGRID = 'https://api.trongrid.io';
const CPC_MAINNET_USDT = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';
const CPC_MAINNET_USDT_HEX = '41a614f803b6fd780986a42c78ec9c7f77e6ded13c';

function cpcLiveRequire(bool $ok, string $reason): void {
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}
function cpcLiveInfo(string $name, array $data): void {
    echo 'CPC_TRON_LIVE_' . $name . '=' . json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
}
function cpcLiveDigits(string $amount): bool {
    return preg_match('/^[0-9]+$/D', $amount) === 1 && ltrim($amount, '0') !== '';
}
function cpcLivePositiveAmount(string $amount): string {
    cpcLiveRequire(cpcLiveDigits($amount), 'Live Transfer amount must be a positive base-10 integer.');
    return ltrim($amount, '0');
}

try {
    $client = new CpcLiveCapturedHttp(new StreamHttpClient());
    $apiKey = trim((string)(getenv('CPC_TRON_API_KEY') ?: ''));
    $headers = ['Accept' => 'application/json'];
    if ($apiKey !== '') $headers['TRON-PRO-API-KEY'] = $apiKey;
    $verifier = new TronGridUsdtVerifier(
        $client,
        new TronNetworkConfig(CPC_MAINNET_TRONGRID, CPC_MAINNET_USDT, $apiKey)
    );
    cpcLiveRequire(
        AddressCodec::normalizeToHex(CPC_MAINNET_USDT) === CPC_MAINNET_USDT_HEX,
        'Mainnet USDT contract mapping drifted.'
    );

    $hash = strtolower(trim((string)(getenv('CPC_TRON_TX_HASH') ?: '')));
    $receiver = trim((string)(getenv('CPC_TRON_RECEIVER') ?: ''));
    $amount = trim((string)(getenv('CPC_TRON_EXPECTED_RAW') ?: ''));
    $createdAt = trim((string)(getenv('CPC_TRON_INVOICE_CREATED_AT_UTC') ?: ''));

    if ($hash === '') {
        // DISCOVERY is explicitly read-only. The fresh observed event is NOT
        // proof of a merchant-originated payment or a pre-existing invoice.
        $url = CPC_MAINNET_TRONGRID
            . '/v1/contracts/' . CPC_MAINNET_USDT
            . '/events?event_name=Transfer&only_confirmed=true&limit=15';
        $response = $client->get($url, $headers, 20);
        cpcLiveRequire($response->statusCode === 200,
            'Live TronGrid confirmed-event listing returned HTTP ' . $response->statusCode);
        $decoded = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        cpcLiveRequire(is_array($decoded) && !empty($decoded['data']) && is_array($decoded['data']),
            'Live mainnet event listing returned no confirmed USDT Transfers.');

        $sample = null;
        foreach ($decoded['data'] as $event) {
            if (!is_array($event) || strtolower((string)($event['event_name'] ?? '')) !== 'transfer') continue;
            $contract = AddressCodec::normalizeToHex((string)($event['contract_address'] ?? ''));
            if ($contract !== CPC_MAINNET_USDT_HEX) continue;
            $id = strtolower((string)($event['transaction_id'] ?? ''));
            $to = (string)($event['result']['to'] ?? $event['result']['_to'] ?? '');
            $value = (string)($event['result']['value'] ?? $event['result']['_value'] ?? '');
            $ts = (int)($event['block_timestamp'] ?? 0);
            if (!preg_match('/^[a-f0-9]{64}$/D', $id)
                || AddressCodec::normalizeToHex($to) === ''
                || !cpcLiveDigits($value)
                || $ts <= 0) continue;
            $sample = ['tx'=>$id, 'to'=>$to, 'amount'=>$value, 'timestamp'=>$ts];
            break;
        }
        cpcLiveRequire(is_array($sample),
            'No correctly formed confirmed mainnet USDT transfer in sample; refusing to manufacture evidence.');
        $hash = $sample['tx'];
        $receiver = $sample['to'];
        $amount = $sample['amount'];
        cpcLiveInfo('OBSERVED', [
            'mode'=>'read_only_observed_transfer',
            'tx'=>$hash,
            'receiver'=>AddressCodec::formatForDisplay($receiver),
            'amount_raw'=>$amount,
            'block_timestamp_ms'=>$sample['timestamp'],
        ]);
    } else {
        cpcLiveRequire(preg_match('/^[a-f0-9]{64}$/D', $hash) === 1,
            'CPC_TRON_TX_HASH must be a confirmed 64-hex-character transaction hash.');
        cpcLiveRequire($receiver !== '' && AddressCodec::normalizeToHex($receiver) !== '',
            'CPC_TRON_RECEIVER must be a valid public TRON receiving address.');
        cpcLiveRequire($createdAt !== '' && strtotime($createdAt . ' UTC') !== false,
            'A recorded real invoice-created UTC timestamp is required for supplied-tx checks.');
        cpcLiveInfo('MODE', ['mode'=>'operator_supplied_existing_payment',
            'tx'=>$hash, 'receiver'=>AddressCodec::formatForDisplay($receiver)]);
    }
    $amount = cpcLivePositiveAmount($amount);

    $context = $createdAt === '' ? null : $createdAt;
    $valid = $verifier->verify(new VerificationRequest($hash, $receiver, $amount, $context));
    cpcLiveRequire($valid->isOk(),
        'Live TronGrid verifier did not accept confirmed matching transfer; code='
        . ($valid->code() ?? 'unknown'));
    $fields = $valid->toArray();
    cpcLiveRequire(cpcLiveDigits((string)($fields['amount_raw'] ?? '')),
        'Live verifier returned malformed transfer amount.');
    cpcLiveInfo('MATCH', [
        'ok'=>true, 'code'=>'payment_match',
        'tx'=>$hash, 'amount_raw'=>(string)$fields['amount_raw'],
        'block_number'=>$fields['block_number'] ?? null,
        'block_timestamp'=>$fields['block_timestamp'] ?? null,
    ]);

    $wrong = $receiver !== '411111111111111111111111111111111111111111'
        ? '411111111111111111111111111111111111111111'
        : '412222222222222222222222222222222222222222';
    $wrongResult = $verifier->verify(new VerificationRequest($hash, $wrong, $amount, $context));
    cpcLiveRequire(!$wrongResult->isOk() && $wrongResult->code()==='receiver_mismatch',
        'Live provider wrong-receiver negative unexpectedly passed: ' . ($wrongResult->code() ?? 'unknown'));

    // Arbitrary-precision increment without converting raw USDT into a PHP int.
    $chars = str_split($amount);
    $carry = 1;
    for ($i=count($chars)-1; $i>=0 && $carry; --$i) {
        $n=(int)$chars[$i]+1;
        $chars[$i]=(string)($n%10);
        $carry=$n>9?1:0;
    }
    if ($carry) array_unshift($chars, '1');
    $tooMuch=implode('', $chars);
    $lowResult = $verifier->verify(new VerificationRequest($hash, $receiver, $tooMuch, $context));
    cpcLiveRequire(!$lowResult->isOk() && $lowResult->code()==='amount_too_low',
        'Live provider underpayment negative unexpectedly passed: ' . ($lowResult->code() ?? 'unknown'));

    // For discovery, manufactured invoice time is only a NEGATIVE check: we
    // demonstrate that historical transactions cannot pay a future invoice.
    $block = strtotime((string)($fields['block_timestamp'] ?? ''));
    cpcLiveRequire($block !== false && $block > 0, 'Real block time is missing.');
    $futureInvoiceTime = gmdate('Y-m-d H:i:s', $block + 900);
    $oldResult = $verifier->verify(new VerificationRequest($hash,$receiver,$amount,$futureInvoiceTime));
    cpcLiveRequire(!$oldResult->isOk() && $oldResult->code()==='old_transaction',
        'Historical replay to a newly created invoice was not rejected.');

    cpcLiveInfo('ACCEPTANCE', [
        'ok'=>true,
        'mode'=>$createdAt === '' ? 'read_only_observed_transfer' : 'operator_supplied_existing_payment',
        'positive_live_provider_match'=>true,
        'wrong_receiver_rejected'=>true,
        'underpayment_rejected'=>true,
        'future_invoice_replay_rejected'=>true,
        'woo_order_settled'=>false,
        'funds_sent_by_test'=>false,
        'network_requests'=>$client->networkRequests,
        'negative_cases_replayed_same_live_http_bytes'=>true,
    ]);
} catch (Throwable $e) {
    fwrite(STDERR, 'CPC_TRON_LIVE_FAIL=' . $e->getMessage() . PHP_EOL);
    exit(1);
}
