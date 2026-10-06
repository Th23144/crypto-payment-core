<?php
namespace CryptoPaymentRuntime\Api;

use CryptoPaymentCore\Application\Command\CreatePayment;
use CryptoPaymentCore\Application\Command\SubmitTransaction;
use CryptoPaymentCore\Application\PaymentApplicationService;
use CryptoPaymentCore\Contracts\AssetRegistry;
use CryptoPaymentCore\Contracts\Clock;
use CryptoPaymentCore\Contracts\LockManager;
use CryptoPaymentCore\Contracts\PaymentRepository;
use CryptoPaymentRuntime\Asset\ConfiguredAssetRegistry;
use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Repository\IdempotencyStore;
use CryptoPaymentRuntime\ReceivingAddress\ReceivingAddressStore;
use CryptoPaymentRuntime\Support\IdGenerator;

final class Application {
    public const VERSION = '0.7.1-dev';

    public function __construct(
        private readonly RuntimeConfig $config,
        private readonly PaymentApplicationService $service,
        private readonly PaymentRepository $payments,
        private readonly IdempotencyStore $idempotency,
        private readonly LockManager $locks,
        private readonly Clock $clock,
        ?AssetRegistry $assets = null,
        private readonly ?ReceivingAddressStore $receivingAddresses = null
    ) {
        $this->assets = $assets ?? new ConfiguredAssetRegistry($config);
    }

    private readonly AssetRegistry $assets;

    public function handle(Request $request): Response {
        try {
            if ($request->method==='GET' && $request->path==='/health') {
                return Response::json(200,['ok'=>true,'service'=>'crypto-payment-core','version'=>self::VERSION]);
            }
            if ($request->method==='GET' && $request->path==='/ready') {
                return Response::json(200,['ready'=>true,'service'=>'crypto-payment-core','version'=>self::VERSION]);
            }
            $this->authenticate($request);

            if ($request->method==='GET' && $request->path==='/v1/assets') return $this->listAssets();
            if ($request->method==='GET' && $request->path==='/v1/receiving-addresses') return $this->listReceivingAddresses();
            if ($request->method==='POST' && $request->path==='/v1/receiving-addresses') return $this->registerReceivingAddress($request);
            if ($request->method==='POST' && preg_match('#^/v1/receiving-addresses/([A-Za-z0-9_-]+)/retire$#',$request->path,$m)) return $this->retireReceivingAddress($m[1]);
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
        $required=['external_reference','chain','expected_amount_raw','fiat_currency','fiat_amount'];
        foreach($required as $field) if (!array_key_exists($field,$d) || $d[$field]==='') throw new ApiException(422,'missing_field','Missing required field: '.$field);

        $assetField=trim((string)($d['asset'] ?? ''));
        $legacyTokenField=trim((string)($d['token'] ?? ''));
        if ($assetField==='' && $legacyTokenField==='') {
            throw new ApiException(422,'missing_field','Missing required field: asset');
        }
        if ($assetField!=='' && $legacyTokenField!=='' && strtoupper($assetField)!==strtoupper($legacyTokenField)) {
            throw new ApiException(422,'asset_alias_conflict','asset and legacy token fields must identify the same asset.');
        }

        $chain=strtoupper((string)$d['chain']);
        $assetCode=strtoupper($assetField!=='' ? $assetField : $legacyTokenField);
        $asset=$this->assets->find($chain,$assetCode);
        if ($asset===null) throw new ApiException(422,'unsupported_asset','The requested chain/asset pair is not enabled.');

        if (array_key_exists('token_decimals',$d)) {
            if (!is_int($d['token_decimals']) && !(is_string($d['token_decimals']) && ctype_digit($d['token_decimals']))) {
                throw new ApiException(422,'invalid_field','token_decimals must be an integer.');
            }
            if ((int)$d['token_decimals'] !== $asset->decimals()) {
                throw new ApiException(422,'asset_definition_mismatch','token_decimals does not match the configured asset.');
            }
        }

        $policy=$d['payment_policy']??[];
        if(!is_array($policy)) throw new ApiException(422,'invalid_field','payment_policy must be an object.');
        foreach(['allow_partial','accept_late_payment','track_overpayment'] as $boolField) {
            if(array_key_exists($boolField,$policy) && !is_bool($policy[$boolField])) {
                throw new ApiException(422,'invalid_field','payment_policy.'.$boolField.' must be boolean.');
            }
        }
        $minPartial=null;
        if(array_key_exists('min_partial_amount_raw',$policy) && $policy['min_partial_amount_raw']!==null) {
            $minPartial=(string)$policy['min_partial_amount_raw'];
            if(!preg_match('/^[0-9]+$/',$minPartial) || preg_match('/^0+$/',$minPartial)) {
                throw new ApiException(422,'invalid_field','payment_policy.min_partial_amount_raw must be a positive raw integer string.');
            }
            if(empty($policy['allow_partial'])) {
                throw new ApiException(422,'invalid_field','payment_policy.min_partial_amount_raw requires allow_partial=true.');
            }
            if(\CryptoPaymentCore\Support\DecimalInteger::compare($minPartial,(string)$d['expected_amount_raw'])>0) {
                throw new ApiException(422,'invalid_field','payment_policy.min_partial_amount_raw cannot exceed expected_amount_raw.');
            }
        }

        $grace=0;
        if(array_key_exists('grace_period_seconds',$policy)) {
            if(!is_int($policy['grace_period_seconds']) && !(is_string($policy['grace_period_seconds']) && ctype_digit($policy['grace_period_seconds']))) {
                throw new ApiException(422,'invalid_field','payment_policy.grace_period_seconds must be an integer.');
            }
            $grace=(int)$policy['grace_period_seconds'];
            if($grace<0||$grace>604800) throw new ApiException(422,'invalid_field','payment_policy.grace_period_seconds must be between 0 and 604800.');
        }

        $expires=null;
        if(array_key_exists('expires_in_seconds',$policy) && $policy['expires_in_seconds']!==null) {
            if(!is_int($policy['expires_in_seconds']) && !(is_string($policy['expires_in_seconds']) && ctype_digit($policy['expires_in_seconds']))) {
                throw new ApiException(422,'invalid_field','payment_policy.expires_in_seconds must be an integer.');
            }
            $expires=(int)$policy['expires_in_seconds'];
            if($expires<1||$expires>2592000) throw new ApiException(422,'invalid_field','payment_policy.expires_in_seconds must be between 1 and 2592000.');
        }

        $directReceiver=trim((string)($d['receiver_address']??''));
        $receiverMode=$directReceiver!==''?'direct':'inventory';
        if($receiverMode==='inventory' && $this->receivingAddresses===null) {
            throw new ApiException(422,'missing_field','receiver_address is required because receiving-address inventory is unavailable.');
        }
        if($receiverMode==='direct' && !$this->assets->isValidReceiver($asset,$directReceiver)) {
            throw new ApiException(422,'invalid_receiver_address','receiver_address is invalid for the selected chain.');
        }

        $normalized=[
            'external_reference'=>(string)$d['external_reference'], 'chain'=>$asset->chainCode(), 'token'=>$asset->assetCode(),
            'token_decimals'=>$asset->decimals(), 'expected_amount_raw'=>(string)$d['expected_amount_raw'],
            'receiver_address'=>$directReceiver!==''?$directReceiver:null, 'receiver_mode'=>$receiverMode,
            'fiat_currency'=>strtoupper((string)$d['fiat_currency']), 'fiat_amount'=>(string)$d['fiat_amount'],
            'payment_policy'=>[
                'allow_partial'=>(bool)($policy['allow_partial']??false),
                'expires_in_seconds'=>$expires,
                'accept_late_payment'=>(bool)($policy['accept_late_payment']??false),
                'track_overpayment'=>(bool)($policy['track_overpayment']??false),
                'min_partial_amount_raw'=>$minPartial,
                'grace_period_seconds'=>$grace,
            ],
        ];
        if (!preg_match('/^[0-9]+$/',$normalized['expected_amount_raw'])) throw new ApiException(422,'invalid_field','expected_amount_raw must be an unsigned integer string.');
        if ($normalized['expected_amount_raw']==='0' || preg_match('/^0+$/',$normalized['expected_amount_raw'])) throw new ApiException(422,'invalid_field','expected_amount_raw must be greater than zero.');
        if (!preg_match('/^[A-Z]{3,8}$/',$normalized['fiat_currency'])) throw new ApiException(422,'invalid_field','fiat_currency must be an uppercase currency code.');
        if (!preg_match('/^[0-9]+(?:\.[0-9]+)?$/',$normalized['fiat_amount'])) throw new ApiException(422,'invalid_field','fiat_amount must be a non-negative decimal string.');
        if (strlen($normalized['external_reference'])>200) throw new ApiException(422,'invalid_field','external_reference is too long.');
        $hash=hash('sha256',json_encode($normalized,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));

        return $this->locks->synchronized('idempotency:'.$key,function() use($key,$hash,$normalized,$asset): Response {
            $existing=$this->idempotency->get($key);
            if ($existing!==null) {
                if (!hash_equals((string)$existing['request_hash'],$hash)) throw new ApiException(409,'idempotency_conflict','This Idempotency-Key was already used with a different request.');
                $payment=$this->payments->findById((string)$existing['payment_id']);
                if ($payment===null) throw new ApiException(409,'idempotency_orphaned','Idempotency record exists but its payment is unavailable.');
                return Response::json(200,['data'=>PaymentView::from($payment),'meta'=>['idempotent_replay'=>true]]);
            }

            $existingByReference=$this->payments->findByExternalReference($normalized['external_reference']);
            if($existingByReference!==null) {
                $this->idempotency->put($key,$hash,$existingByReference->id(),$this->clock->now()->format(DATE_ATOM));
                return Response::json(200,['data'=>PaymentView::from($existingByReference),'meta'=>['idempotent_replay'=>true]]);
            }

            $paymentId=IdGenerator::payment();
            $receiver=$normalized['receiver_address'];
            if($normalized['receiver_mode']==='inventory') {
                $assignment=$this->receivingAddresses?->reserve(
                    $normalized['chain'],$normalized['token'],$paymentId,$this->clock->now()
                );
                if($assignment===null) {
                    throw new ApiException(409,'receiving_address_unavailable','No available receiving address exists for this chain/asset.');
                }
                $receiver=(string)$assignment['address'];
            }

            $result=$this->service->create(new CreatePayment(
                $paymentId, IdGenerator::invoice(), $normalized['external_reference'], $normalized['chain'], $normalized['token'],
                $normalized['token_decimals'], $normalized['expected_amount_raw'], (string)$receiver, $normalized['fiat_currency'], $normalized['fiat_amount'],
                $normalized['payment_policy']['allow_partial'], $normalized['payment_policy']['expires_in_seconds'],
                $normalized['payment_policy']['accept_late_payment'], $normalized['payment_policy']['track_overpayment'],
                $normalized['payment_policy']['min_partial_amount_raw'], $normalized['payment_policy']['grace_period_seconds']
            ));
            $this->idempotency->put($key,$hash,$result->payment->id(),$this->clock->now()->format(DATE_ATOM));
            return Response::json($result->code==='payment_created'?201:200,['data'=>PaymentView::from($result->payment),'meta'=>['idempotent_replay'=>$result->code!=='payment_created']]);
        });
    }

    private function registerReceivingAddress(Request $r): Response {
        if($this->receivingAddresses===null) throw new ApiException(503,'receiving_address_store_unavailable','Receiving-address inventory is unavailable.');
        $d=$r->json();
        foreach(['chain','asset','address'] as $field) {
            if(!isset($d[$field]) || trim((string)$d[$field])==='') throw new ApiException(422,'missing_field','Missing required field: '.$field);
        }
        $chain=strtoupper(trim((string)$d['chain']));
        $assetCode=strtoupper(trim((string)$d['asset']));
        $asset=$this->assets->find($chain,$assetCode);
        if($asset===null) throw new ApiException(422,'unsupported_asset','The requested chain/asset pair is not enabled.');
        $address=trim((string)$d['address']);
        if(!$this->assets->isValidReceiver($asset,$address)) throw new ApiException(422,'invalid_receiver_address','address is invalid for the selected chain.');
        $label=array_key_exists('label',$d)&&$d['label']!==null?trim((string)$d['label']):null;
        if($label!==null&&strlen($label)>100) throw new ApiException(422,'invalid_field','label is too long.');

        $row=$this->receivingAddresses->register(
            $asset->chainCode(),$asset->assetCode(),$asset->networkCode(),$address,$label,$this->clock->now()
        );
        return Response::json(201,['data'=>$row]);
    }

    private function listReceivingAddresses(): Response {
        if($this->receivingAddresses===null) throw new ApiException(503,'receiving_address_store_unavailable','Receiving-address inventory is unavailable.');
        return Response::json(200,['data'=>$this->receivingAddresses->all(500)]);
    }

    private function retireReceivingAddress(string $id): Response {
        if($this->receivingAddresses===null) throw new ApiException(503,'receiving_address_store_unavailable','Receiving-address inventory is unavailable.');
        if(!$this->receivingAddresses->retire($id,$this->clock->now())) {
            throw new ApiException(409,'receiving_address_not_retirable','Only an available receiving address can be retired.');
        }
        return Response::json(200,['data'=>['id'=>$id,'status'=>'retired']]);
    }

    private function listAssets(): Response {
        return Response::json(200,[
            'data'=>array_map(static fn($asset)=>$asset->toPublicArray(),$this->assets->all()),
        ]);
    }

    private function getPayment(string $id): Response {
        $payment=$this->payments->findById($id);
        if ($payment===null) throw new ApiException(404,'payment_not_found','Payment not found.');
        $payment=$this->service->refresh($id);
        return Response::json(200,['data'=>PaymentView::from($payment)]);
    }

    private function submitTransaction(string $id, Request $r): Response {
        $payment=$this->payments->findById($id);
        if ($payment===null) throw new ApiException(404,'payment_not_found','Payment not found.');
        $invoice=$payment->invoice();
        $asset=$this->assets->find($invoice->chainCode(),$invoice->tokenCode());
        if ($asset===null) throw new ApiException(409,'asset_configuration_unavailable','The payment asset is no longer configured.');

        $d=$r->json();
        $tx=$this->assets->normalizeTransactionReference($asset,(string)($d['transaction_hash'] ?? ''));
        if ($tx==='') throw new ApiException(422,'invalid_transaction_reference','transaction_hash is invalid for the selected chain.');

        $result=$this->service->submit(new SubmitTransaction($id,$tx));
        $status=$result->ok ? 200 : ($result->retryable ? 422 : 409);
        if (!$result->ok && in_array($result->code,['tron_api_error','tron_api_invalid_response','chain_provider_error','chain_provider_invalid_response'],true)) $status=503;
        if (!$result->ok && in_array($result->code,['not_found_or_unconfirmed','tx_not_found_or_unconfirmed','insufficient_confirmations','insufficient_finality','late_payment'],true)) $status=202;
        return Response::json($status,[
            'data'=>PaymentView::from($result->payment),
            'result'=>['ok'=>$result->ok,'code'=>$result->code,'retryable'=>$result->retryable],
        ]);
    }
}
