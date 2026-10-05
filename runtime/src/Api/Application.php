<?php
namespace CryptoPaymentRuntime\Api;

use CryptoPaymentCore\Application\Command\CreatePayment;
use CryptoPaymentCore\Application\Command\SubmitTransaction;
use CryptoPaymentCore\Application\PaymentApplicationService;
use CryptoPaymentCore\Contracts\Clock;
use CryptoPaymentCore\Contracts\LockManager;
use CryptoPaymentCore\Contracts\PaymentRepository;
use CryptoPaymentCore\Tron\AddressCodec;
use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Repository\IdempotencyStore;
use CryptoPaymentRuntime\Support\IdGenerator;

final class Application {
    public const VERSION = '0.4.0-dev';

    public function __construct(
        private readonly RuntimeConfig $config,
        private readonly PaymentApplicationService $service,
        private readonly PaymentRepository $payments,
        private readonly IdempotencyStore $idempotency,
        private readonly LockManager $locks,
        private readonly Clock $clock
    ) {}

    public function handle(Request $request): Response {
        try {
            if ($request->method==='GET' && $request->path==='/health') {
                return Response::json(200,['ok'=>true,'service'=>'crypto-payment-core','version'=>self::VERSION]);
            }
            if ($request->method==='GET' && $request->path==='/ready') {
                return Response::json(200,['ready'=>true,'service'=>'crypto-payment-core','version'=>self::VERSION]);
            }
            $this->authenticate($request);

            if ($request->method==='POST' && $request->path==='/v1/payments') return $this->createPayment($request);
            if ($request->method==='GET' && preg_match('#^/v1/payments/([A-Za-z0-9_-]+)$#',$request->path,$m)) return $this->getPayment($m[1]);
            if ($request->method==='POST' && preg_match('#^/v1/payments/([A-Za-z0-9_-]+)/transactions$#',$request->path,$m)) return $this->submitTransaction($m[1],$request);

            throw new ApiException(404,'not_found','Endpoint not found.');
        } catch (ApiException $e) {
            return Response::json($e->status,['error'=>['code'=>$e->errorCode,'message'=>$e->getMessage()]]);
        } catch (\InvalidArgumentException $e) {
            return Response::json(422,['error'=>['code'=>'invalid_request','message'=>$e->getMessage()]]);
        } catch (\Throwable $e) {
            return Response::json(500,['error'=>['code'=>'internal_error','message'=>'Internal server error.']]);
        }
    }

    private function authenticate(Request $r): void {
        if ($this->config->apiKey==='' && $this->config->allowInsecureDev) return;
        $auth=$r->header('Authorization');
        $expected='Bearer '.$this->config->apiKey;
        if ($auth==='' || !hash_equals($expected,$auth)) throw new ApiException(401,'unauthorized','A valid Bearer API key is required.');
    }

    private function createPayment(Request $r): Response {
        $key=$r->header('Idempotency-Key');
        if ($key==='' || strlen($key)>200 || !preg_match('/^[A-Za-z0-9._:-]+$/',$key)) {
            throw new ApiException(400,'invalid_idempotency_key','A valid Idempotency-Key header is required.');
        }
        $d=$r->json();
        $required=['external_reference','chain','token','token_decimals','expected_amount_raw','receiver_address','fiat_currency','fiat_amount'];
        foreach($required as $field) if (!array_key_exists($field,$d) || $d[$field]==='') throw new ApiException(422,'missing_field','Missing required field: '.$field);
        if (!is_int($d['token_decimals']) && !(is_string($d['token_decimals']) && ctype_digit($d['token_decimals']))) throw new ApiException(422,'invalid_field','token_decimals must be an integer.');
        $normalized=[
            'external_reference'=>(string)$d['external_reference'], 'chain'=>strtoupper((string)$d['chain']), 'token'=>strtoupper((string)$d['token']),
            'token_decimals'=>(int)$d['token_decimals'], 'expected_amount_raw'=>(string)$d['expected_amount_raw'],
            'receiver_address'=>(string)$d['receiver_address'], 'fiat_currency'=>strtoupper((string)$d['fiat_currency']), 'fiat_amount'=>(string)$d['fiat_amount'],
        ];
        if (!preg_match('/^[0-9]+$/',$normalized['expected_amount_raw'])) throw new ApiException(422,'invalid_field','expected_amount_raw must be an unsigned integer string.');
        if ($normalized['token_decimals']<0 || $normalized['token_decimals']>30) throw new ApiException(422,'invalid_field','token_decimals must be between 0 and 30.');
        if ($normalized['expected_amount_raw']==='0' || preg_match('/^0+$/',$normalized['expected_amount_raw'])) throw new ApiException(422,'invalid_field','expected_amount_raw must be greater than zero.');
        if ($normalized['chain']!=='TRON' || $normalized['token']!=='USDT' || $normalized['token_decimals']!==6) throw new ApiException(422,'unsupported_asset','M4 supports TRON / USDT-TRC20 with 6 decimals only.');
        if (AddressCodec::normalizeToHex($normalized['receiver_address'])==='') throw new ApiException(422,'invalid_receiver_address','receiver_address must be a valid TRON address.');
        if (!preg_match('/^[A-Z]{3,8}$/',$normalized['fiat_currency'])) throw new ApiException(422,'invalid_field','fiat_currency must be an uppercase currency code.');
        if (!preg_match('/^[0-9]+(?:\.[0-9]+)?$/',$normalized['fiat_amount'])) throw new ApiException(422,'invalid_field','fiat_amount must be a non-negative decimal string.');
        if (strlen($normalized['external_reference'])>200) throw new ApiException(422,'invalid_field','external_reference is too long.');
        $hash=hash('sha256',json_encode($normalized,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));

        return $this->locks->synchronized('idempotency:'.$key,function() use($key,$hash,$normalized): Response {
            $existing=$this->idempotency->get($key);
            if ($existing!==null) {
                if (!hash_equals((string)$existing['request_hash'],$hash)) throw new ApiException(409,'idempotency_conflict','This Idempotency-Key was already used with a different request.');
                $payment=$this->payments->findById((string)$existing['payment_id']);
                if ($payment===null) throw new ApiException(409,'idempotency_orphaned','Idempotency record exists but its payment is unavailable.');
                return Response::json(200,['data'=>PaymentView::from($payment),'meta'=>['idempotent_replay'=>true]]);
            }

            $result=$this->service->create(new CreatePayment(
                IdGenerator::payment(), IdGenerator::invoice(), $normalized['external_reference'], $normalized['chain'], $normalized['token'],
                $normalized['token_decimals'], $normalized['expected_amount_raw'], $normalized['receiver_address'], $normalized['fiat_currency'], $normalized['fiat_amount']
            ));
            $this->idempotency->put($key,$hash,$result->payment->id(),$this->clock->now()->format(DATE_ATOM));
            return Response::json($result->code==='payment_created'?201:200,['data'=>PaymentView::from($result->payment),'meta'=>['idempotent_replay'=>$result->code!=='payment_created']]);
        });
    }

    private function getPayment(string $id): Response {
        $payment=$this->payments->findById($id);
        if ($payment===null) throw new ApiException(404,'payment_not_found','Payment not found.');
        return Response::json(200,['data'=>PaymentView::from($payment)]);
    }

    private function submitTransaction(string $id, Request $r): Response {
        if ($this->payments->findById($id)===null) throw new ApiException(404,'payment_not_found','Payment not found.');
        $d=$r->json(); $tx=strtolower(trim((string)($d['transaction_hash'] ?? '')));
        if (!preg_match('/^[a-f0-9]{64}$/',$tx)) throw new ApiException(422,'invalid_transaction_reference','TRON transaction_hash must be a 64-character hexadecimal string.');
        $result=$this->service->submit(new SubmitTransaction($id,$tx));
        $status=$result->ok ? 200 : ($result->retryable ? 422 : 409);
        if (!$result->ok && in_array($result->code,['tron_api_error','tron_api_invalid_response'],true)) $status=503;
        return Response::json($status,[
            'data'=>PaymentView::from($result->payment),
            'result'=>['ok'=>$result->ok,'code'=>$result->code,'retryable'=>$result->retryable],
        ]);
    }
}
