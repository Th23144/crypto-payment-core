<?php
namespace CryptoPaymentRuntime\Api;

use CryptoPaymentCore\Application\Command\CreatePayment;
use CryptoPaymentCore\Application\Command\SubmitTransaction;
use CryptoPaymentCore\Application\PaymentApplicationService;
use CryptoPaymentCore\Contracts\AssetRegistry;
use CryptoPaymentCore\Contracts\Clock;
use CryptoPaymentCore\Contracts\EventPublisher;
use CryptoPaymentCore\Contracts\LockManager;
use CryptoPaymentCore\Domain\Event\DomainEvent;
use CryptoPaymentCore\Domain\Exception\PaymentStateException;
use CryptoPaymentCore\Contracts\PaymentRepository;
use CryptoPaymentCore\Quote\QuoteEngine;
use CryptoPaymentCore\Quote\QuoteUnavailable;
use CryptoPaymentCore\PaymentRequest\PaymentRequestBuilder;
use CryptoPaymentRuntime\Asset\ConfiguredAssetRegistry;
use CryptoPaymentRuntime\Asset\EvmPresetCatalog;
use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Repository\IdempotencyStore;
use CryptoPaymentRuntime\ReceivingAddress\ReceivingAddressStore;
use CryptoPaymentRuntime\ReceivingAddress\ReceivingAddressInventoryException;
use CryptoPaymentRuntime\ReceivingAddress\ReceivingAddressReplenisher;
use CryptoPaymentRuntime\ReceivingAddress\ReceivingAddressDerivationException;
use CryptoPaymentRuntime\Quote\QuoteStore;
use CryptoPaymentRuntime\Quote\QuoteView;
use CryptoPaymentRuntime\Support\IdGenerator;
use CryptoPaymentRuntime\Checkout\CheckoutSession;
use CryptoPaymentRuntime\Checkout\CheckoutSessionStore;
use CryptoPaymentRuntime\Checkout\CheckoutSessionView;
use CryptoPaymentRuntime\Checkout\BrowserCheckoutRenderer;

final class Application {
    public const VERSION = '0.9.0-dev';

    public function __construct(
        private readonly RuntimeConfig $config,
        private readonly PaymentApplicationService $service,
        private readonly PaymentRepository $payments,
        private readonly IdempotencyStore $idempotency,
        private readonly LockManager $locks,
        private readonly Clock $clock,
        ?AssetRegistry $assets = null,
        private readonly ?ReceivingAddressStore $receivingAddresses = null,
        private readonly ?QuoteEngine $quoteEngine = null,
        private readonly ?QuoteStore $quotes = null,
        ?PaymentRequestBuilder $paymentRequests = null,
        private readonly ?CheckoutSessionStore $checkoutSessions = null,
        private readonly ?EventPublisher $events = null,
        private readonly ?ReceivingAddressReplenisher $receivingReplenisher = null
    ) {
        $this->assets = $assets ?? new ConfiguredAssetRegistry($config);
        $this->paymentRequests = $paymentRequests ?? new PaymentRequestBuilder();
    }

    private readonly AssetRegistry $assets;
    private readonly PaymentRequestBuilder $paymentRequests;

    public function handle(Request $request): Response {
        try {
            if ($request->method==='GET' && $request->path==='/health') {
                return Response::json(200,['ok'=>true,'service'=>'crypto-payment-core','version'=>self::VERSION]);
            }
            if ($request->method==='GET' && $request->path==='/ready') {
                return Response::json(200,['ready'=>true,'service'=>'crypto-payment-core','version'=>self::VERSION]);
            }
            if ($request->method==='GET' && preg_match('#^/checkout/([A-Za-z0-9_-]+)$#',$request->path,$m)) {
                return $this->getBrowserCheckoutSession($m[1]);
            }
            if ($request->method==='GET' && preg_match('#^/public/checkout-sessions/([A-Za-z0-9_-]+)$#',$request->path,$m)) {
                return $this->getPublicCheckoutSession($m[1]);
            }
            $this->authenticate($request);

            if ($request->method==='GET' && $request->path==='/v1/assets') return $this->listAssets();
            if ($request->method==='GET' && $request->path==='/v1/evm-presets') return $this->listEvmPresets();
            if ($request->method==='POST' && $request->path==='/v1/quotes') return $this->createQuote($request);
            if ($request->method==='GET' && preg_match('#^/v1/quotes/([A-Za-z0-9_-]+)$#',$request->path,$m)) return $this->getQuote($m[1]);
            if ($request->method==='POST' && $request->path==='/v1/checkout-sessions') return $this->createCheckoutSession($request);
            if ($request->method==='GET' && preg_match('#^/v1/checkout-sessions/(checkout_[a-f0-9]{24})$#',$request->path,$m)) return $this->getCheckoutSession($m[1]);
            if ($request->method==='GET' && preg_match('#^/v1/payments/([A-Za-z0-9_-]+)/payment-request$#',$request->path,$m)) return $this->getPaymentRequest($m[1]);
            if ($request->method==='GET' && $request->path==='/v1/receiving-addresses') return $this->listReceivingAddresses();
            if ($request->method==='GET' && $request->path==='/v1/receiving-addresses/summary') return $this->receivingAddressSummary();
            if ($request->method==='GET' && $request->path==='/v1/receiving-addresses/export') return $this->exportReceivingAddresses();
            if ($request->method==='GET' && $request->path==='/v1/receiving-addresses/derivation-sources') return $this->receivingAddressDerivationSources();
            if ($request->method==='POST' && $request->path==='/v1/receiving-addresses/derive') return $this->deriveReceivingAddresses($request);
            if ($request->method==='POST' && $request->path==='/v1/receiving-addresses') return $this->registerReceivingAddress($request);
            if ($request->method==='POST' && $request->path==='/v1/receiving-addresses/bulk') return $this->bulkRegisterReceivingAddresses($request);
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

    private function listEvmPresets():Response {
        return Response::json(200,['data'=>[
            'catalog_version'=>EvmPresetCatalog::VERSION,
            'reviewed_on'=>EvmPresetCatalog::REVIEWED_ON,
            'presets'=>EvmPresetCatalog::publicCatalog(),
        ]]);
    }

    private function createPayment(Request $r): Response {
        $key=$this->requireIdempotencyKey($r);
        $d=$r->json();

        foreach(['external_reference','chain'] as $field) {
            if(!array_key_exists($field,$d)||$d[$field]==='') throw new ApiException(422,'missing_field','Missing required field: '.$field);
        }

        [$chain,$assetCode]=$this->resolveAssetIdentity($d);
        $asset=$this->assets->find($chain,$assetCode);
        if($asset===null) throw new ApiException(422,'unsupported_asset','The requested chain/asset pair is not enabled.');

        if(array_key_exists('token_decimals',$d)) {
            if(!is_int($d['token_decimals'])&&!(is_string($d['token_decimals'])&&ctype_digit($d['token_decimals']))) {
                throw new ApiException(422,'invalid_field','token_decimals must be an integer.');
            }
            if((int)$d['token_decimals']!==$asset->decimals()) {
                throw new ApiException(422,'asset_definition_mismatch','token_decimals does not match the configured asset.');
            }
        }

        $quoteId=trim((string)($d['quote_id']??''));
        $expectedRaw='';
        $fiatCurrency='';
        $fiatAmount='';

        if($quoteId!=='') {
            if($this->quotes===null) throw new ApiException(503,'quote_store_unavailable','Quote storage is unavailable.');
            $quote=$this->quotes->findById($quoteId);
            if($quote===null) throw new ApiException(422,'quote_not_found','quote_id does not exist.');
            if($quote->chainCode()!==$asset->chainCode()||$quote->assetCode()!==$asset->assetCode()) {
                throw new ApiException(409,'quote_asset_mismatch','Quote asset does not match the requested payment asset.');
            }
            if($quote->assetFingerprint()!==null&&!hash_equals($quote->assetFingerprint(),$asset->fingerprint())) {
                throw new ApiException(409,'quote_asset_changed','Asset configuration changed after the quote was created.');
            }
            if($quote->isExpired($this->clock->now())) throw new ApiException(409,'quote_expired','Quote has expired.');

            $expectedRaw=$quote->expectedAmountRaw();
            $fiatCurrency=$quote->fiatCurrency();
            $fiatAmount=$quote->fiatAmount();

            if(isset($d['expected_amount_raw'])&&(string)$d['expected_amount_raw']!==$expectedRaw) {
                throw new ApiException(409,'quote_amount_mismatch','expected_amount_raw conflicts with the locked quote.');
            }
            if(isset($d['fiat_currency'])&&strtoupper((string)$d['fiat_currency'])!==$fiatCurrency) {
                throw new ApiException(409,'quote_fiat_mismatch','fiat_currency conflicts with the locked quote.');
            }
            if(isset($d['fiat_amount'])&&(string)$d['fiat_amount']!==$fiatAmount) {
                throw new ApiException(409,'quote_fiat_mismatch','fiat_amount conflicts with the locked quote.');
            }
        } else {
            foreach(['expected_amount_raw','fiat_currency','fiat_amount'] as $field) {
                if(!array_key_exists($field,$d)||$d[$field]==='') throw new ApiException(422,'missing_field','Missing required field: '.$field);
            }
            $expectedRaw=(string)$d['expected_amount_raw'];
            $fiatCurrency=strtoupper((string)$d['fiat_currency']);
            $fiatAmount=(string)$d['fiat_amount'];
        }

        if(!preg_match('/^[0-9]+$/',$expectedRaw)||preg_match('/^0+$/',$expectedRaw)) {
            throw new ApiException(422,'invalid_field','expected_amount_raw must be a positive unsigned integer string.');
        }
        if(!preg_match('/^[A-Z]{3,8}$/',$fiatCurrency)) throw new ApiException(422,'invalid_field','fiat_currency must be an uppercase currency code.');
        if(!preg_match('/^[0-9]+(?:\.[0-9]+)?$/',$fiatAmount)) throw new ApiException(422,'invalid_field','fiat_amount must be a non-negative decimal string.');

        $policy=$d['payment_policy']??[];
        if(!is_array($policy)) throw new ApiException(422,'invalid_field','payment_policy must be an object.');
        foreach(['allow_partial','accept_late_payment','track_overpayment'] as $boolField) {
            if(array_key_exists($boolField,$policy)&&!is_bool($policy[$boolField])) {
                throw new ApiException(422,'invalid_field','payment_policy.'.$boolField.' must be boolean.');
            }
        }

        $minPartial=null;
        if(array_key_exists('min_partial_amount_raw',$policy)&&$policy['min_partial_amount_raw']!==null) {
            $minPartial=(string)$policy['min_partial_amount_raw'];
            if(!preg_match('/^[0-9]+$/',$minPartial)||preg_match('/^0+$/',$minPartial)) {
                throw new ApiException(422,'invalid_field','payment_policy.min_partial_amount_raw must be a positive raw integer string.');
            }
            if(empty($policy['allow_partial'])) throw new ApiException(422,'invalid_field','payment_policy.min_partial_amount_raw requires allow_partial=true.');
            if(\CryptoPaymentCore\Support\DecimalInteger::compare($minPartial,$expectedRaw)>0) {
                throw new ApiException(422,'invalid_field','payment_policy.min_partial_amount_raw cannot exceed expected_amount_raw.');
            }
        }

        $grace=0;
        if(array_key_exists('grace_period_seconds',$policy)) {
            if(!is_int($policy['grace_period_seconds'])&&!(is_string($policy['grace_period_seconds'])&&ctype_digit($policy['grace_period_seconds']))) {
                throw new ApiException(422,'invalid_field','payment_policy.grace_period_seconds must be an integer.');
            }
            $grace=(int)$policy['grace_period_seconds'];
            if($grace<0||$grace>604800) throw new ApiException(422,'invalid_field','payment_policy.grace_period_seconds must be between 0 and 604800.');
        }

        $expires=null;
        if(array_key_exists('expires_in_seconds',$policy)&&$policy['expires_in_seconds']!==null) {
            if(!is_int($policy['expires_in_seconds'])&&!(is_string($policy['expires_in_seconds'])&&ctype_digit($policy['expires_in_seconds']))) {
                throw new ApiException(422,'invalid_field','payment_policy.expires_in_seconds must be an integer.');
            }
            $expires=(int)$policy['expires_in_seconds'];
            if($expires<1||$expires>2592000) throw new ApiException(422,'invalid_field','payment_policy.expires_in_seconds must be between 1 and 2592000.');
        }

        $directReceiver=trim((string)($d['receiver_address']??''));
        $receiverMode=$directReceiver!==''?'direct':'inventory';
        if($receiverMode==='inventory'&&$this->receivingAddresses===null) {
            throw new ApiException(422,'missing_field','receiver_address is required because receiving-address inventory is unavailable.');
        }
        if($receiverMode==='direct') {
            $directReceiver=$this->assets->normalizeReceiver($asset,$directReceiver);
            if($directReceiver==='') {
                throw new ApiException(422,'invalid_receiver_address','receiver_address is invalid for the selected chain.');
            }
        }

        $normalized=[
            'external_reference'=>(string)$d['external_reference'],
            'chain'=>$asset->chainCode(),'network'=>$asset->networkCode(),'token'=>$asset->assetCode(),'token_decimals'=>$asset->decimals(),
            'quote_id'=>$quoteId!==''?$quoteId:null,
            'expected_amount_raw'=>$expectedRaw,
            'receiver_address'=>$directReceiver!==''?$directReceiver:null,'receiver_mode'=>$receiverMode,
            'fiat_currency'=>$fiatCurrency,'fiat_amount'=>$fiatAmount,
            'payment_policy'=>[
                'allow_partial'=>(bool)($policy['allow_partial']??false),
                'expires_in_seconds'=>$expires,
                'accept_late_payment'=>(bool)($policy['accept_late_payment']??false),
                'track_overpayment'=>(bool)($policy['track_overpayment']??false),
                'min_partial_amount_raw'=>$minPartial,
                'grace_period_seconds'=>$grace,
            ],
        ];
        if(strlen($normalized['external_reference'])>200) throw new ApiException(422,'invalid_field','external_reference is too long.');
        $hash=hash('sha256',json_encode($normalized,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));

        return $this->locks->synchronized('external:'.$normalized['external_reference'],function() use($key,$hash,$normalized):Response {
            return $this->locks->synchronized('idempotency:'.$key,function() use($key,$hash,$normalized):Response {
            $existing=$this->idempotency->get($key);
            if($existing!==null) {
                if(!hash_equals((string)$existing['request_hash'],$hash)) throw new ApiException(409,'idempotency_conflict','This Idempotency-Key was already used with a different request.');
                $payment=$this->payments->findById((string)$existing['payment_id']);
                if($payment===null) throw new ApiException(409,'idempotency_orphaned','Idempotency record exists but its payment is unavailable.');
                return Response::json(200,['data'=>PaymentView::from($payment),'meta'=>['idempotent_replay'=>true]]);
            }

            $existingByReference=$this->payments->findByExternalReference($normalized['external_reference']);
            if($existingByReference!==null) {
                if(!$this->paymentMatchesCreateRequest($existingByReference,$normalized)) {
                    throw new ApiException(
                        409,
                        'external_reference_conflict',
                        'This external_reference already belongs to a payment with different payment semantics.'
                    );
                }
                $this->idempotency->put($key,$hash,$existingByReference->id(),$this->clock->now()->format(DATE_ATOM));
                return Response::json(200,['data'=>PaymentView::from($existingByReference),'meta'=>['idempotent_replay'=>true]]);
            }

            $paymentId=IdGenerator::payment();
            if($normalized['quote_id']!==null) {
                $consume=$this->quotes?->consume($normalized['quote_id'],$paymentId,$this->clock->now())??'not_found';
                if($consume==='expired') throw new ApiException(409,'quote_expired','Quote expired before the payment was created.');
                if($consume==='already_consumed_other') throw new ApiException(409,'quote_already_consumed','Quote is already bound to another payment.');
                if($consume==='not_found') throw new ApiException(409,'quote_unavailable','Quote is unavailable.');
            }

            $receiver=$normalized['receiver_address'];
            if($normalized['receiver_mode']==='inventory') {
                try {
                    $assignment=$this->receivingAddresses?->reserve(
                        $normalized['chain'],$normalized['token'],$normalized['network'],$paymentId,$this->clock->now()
                    );
                } catch(ReceivingAddressInventoryException $e) {
                    throw new ApiException(
                        409,
                        'receiving_address_integrity_error',
                        'Receiving-address inventory requires operator review before this pool can be allocated.'
                    );
                }
                if($assignment===null) throw new ApiException(409,'receiving_address_unavailable','No available receiving address exists for this chain/asset.');
                $receiver=(string)$assignment['address'];
                $this->emitReceivingAddressInventoryAlert($normalized['chain'],$normalized['token'],(string)$assignment['network']);
            }

            try {
                $result=$this->service->create(new CreatePayment(
                    $paymentId,IdGenerator::invoice(),$normalized['external_reference'],$normalized['chain'],$normalized['token'],
                    $normalized['token_decimals'],$normalized['expected_amount_raw'],(string)$receiver,$normalized['fiat_currency'],$normalized['fiat_amount'],
                    $normalized['payment_policy']['allow_partial'],$normalized['payment_policy']['expires_in_seconds'],
                    $normalized['payment_policy']['accept_late_payment'],$normalized['payment_policy']['track_overpayment'],
                    $normalized['payment_policy']['min_partial_amount_raw'],$normalized['payment_policy']['grace_period_seconds'],
                    $normalized['quote_id']
                ));
            } catch(PaymentStateException $e) {
                if($e->errorCode==='external_reference_conflict') {
                    throw new ApiException(409,'external_reference_conflict',$e->getMessage());
                }
                throw $e;
            }
            $this->idempotency->put($key,$hash,$result->payment->id(),$this->clock->now()->format(DATE_ATOM));
            return Response::json($result->code==='payment_created'?201:200,[
                'data'=>PaymentView::from($result->payment),
                'meta'=>['idempotent_replay'=>$result->code!=='payment_created']
            ]);
            });
        });
    }

    private function createQuote(Request $r):Response {
        if($this->quoteEngine===null||$this->quotes===null) {
            throw new ApiException(503,'quote_unavailable','No exchange-rate providers are configured.');
        }
        $key=$this->requireIdempotencyKey($r);
        $d=$r->json();
        foreach(['chain','fiat_currency','fiat_amount'] as $field) {
            if(!array_key_exists($field,$d)||$d[$field]==='') throw new ApiException(422,'missing_field','Missing required field: '.$field);
        }
        [$chain,$assetCode]=$this->resolveAssetIdentity($d);
        $asset=$this->assets->find($chain,$assetCode);
        if($asset===null) throw new ApiException(422,'unsupported_asset','The requested chain/asset pair is not enabled.');

        $fiat=strtoupper(trim((string)$d['fiat_currency']));
        $amount=trim((string)$d['fiat_amount']);
        if(!preg_match('/^[A-Z]{3,8}$/',$fiat)) throw new ApiException(422,'invalid_field','fiat_currency must be an uppercase currency code.');
        if(!preg_match('/^[0-9]+(?:\.[0-9]+)?$/',$amount)||preg_match('/^0+(?:\.0+)?$/',$amount)) {
            throw new ApiException(422,'invalid_field','fiat_amount must be greater than zero.');
        }

        $policy=$d['quote_policy']??[];
        if(!is_array($policy)) throw new ApiException(422,'invalid_field','quote_policy must be an object.');
        $ttl=$this->config->quoteTtlSeconds;
        $spread=$this->config->quoteSpreadBps;
        if(array_key_exists('ttl_seconds',$policy)) {
            if(!is_int($policy['ttl_seconds'])&&!(is_string($policy['ttl_seconds'])&&ctype_digit($policy['ttl_seconds']))) {
                throw new ApiException(422,'invalid_field','quote_policy.ttl_seconds must be an integer.');
            }
            $ttl=(int)$policy['ttl_seconds'];
            if($ttl<1||$ttl>86400) throw new ApiException(422,'invalid_field','quote_policy.ttl_seconds must be between 1 and 86400.');
        }
        if(array_key_exists('spread_bps',$policy)) {
            if(!is_int($policy['spread_bps'])&&!(is_string($policy['spread_bps'])&&ctype_digit($policy['spread_bps']))) {
                throw new ApiException(422,'invalid_field','quote_policy.spread_bps must be an integer.');
            }
            $spread=(int)$policy['spread_bps'];
            if($spread<0||$spread>1000) throw new ApiException(422,'invalid_field','quote_policy.spread_bps must be between 0 and 1000.');
        }

        $normalized=[
            'chain'=>$asset->chainCode(),'asset'=>$asset->assetCode(),
            'fiat_currency'=>$fiat,'fiat_amount'=>$amount,
            'ttl_seconds'=>$ttl,'spread_bps'=>$spread,
        ];
        $hash=hash('sha256',json_encode($normalized,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));

        $existing=$this->quotes->findByIdempotencyKey($key);
        if($existing!==null) {
            if(!hash_equals($existing['request_hash'],$hash)) throw new ApiException(409,'idempotency_conflict','This Idempotency-Key was already used with a different quote request.');
            $q=$existing['quote'];
            return Response::json(200,['data'=>QuoteView::from($q,$this->clock->now(),$this->quotes->consumedPaymentId($q->id())),'meta'=>['idempotent_replay'=>true]]);
        }

        try {
            $candidate=$this->quoteEngine->create(
                IdGenerator::quote(),$asset->chainCode(),$asset->assetCode(),$asset->decimals(),$asset->fingerprint(),
                $fiat,$amount,$this->clock->now(),$ttl,$spread
            );
        } catch(QuoteUnavailable $e) {
            throw new ApiException(503,'quote_unavailable','A reliable exchange-rate quote is unavailable.');
        }

        return $this->locks->synchronized('quote-idempotency:'.$key,function() use($key,$hash,$candidate):Response {
            $existing=$this->quotes?->findByIdempotencyKey($key);
            if($existing!==null) {
                if(!hash_equals($existing['request_hash'],$hash)) throw new ApiException(409,'idempotency_conflict','This Idempotency-Key was already used with a different quote request.');
                $q=$existing['quote'];
                return Response::json(200,['data'=>QuoteView::from($q,$this->clock->now(),$this->quotes?->consumedPaymentId($q->id())),'meta'=>['idempotent_replay'=>true]]);
            }
            $this->quotes?->save($candidate,$key,$hash);
            return Response::json(201,['data'=>QuoteView::from($candidate,$this->clock->now()),'meta'=>['idempotent_replay'=>false]]);
        });
    }

    private function getQuote(string $id):Response {
        if($this->quotes===null) throw new ApiException(503,'quote_store_unavailable','Quote storage is unavailable.');
        $quote=$this->quotes->findById($id);
        if($quote===null) throw new ApiException(404,'quote_not_found','Quote not found.');
        return Response::json(200,['data'=>QuoteView::from($quote,$this->clock->now(),$this->quotes->consumedPaymentId($id))]);
    }

    private function getPaymentRequest(string $paymentId):Response {
        $payment=$this->payments->findById($paymentId);
        if($payment===null) throw new ApiException(404,'payment_not_found','Payment not found.');
        $payment=$this->service->refresh($paymentId);
        $asset=$this->assets->find($payment->invoice()->chainCode(),$payment->invoice()->tokenCode());
        if($asset===null) throw new ApiException(409,'asset_configuration_unavailable','The payment asset is no longer configured.');
        return Response::json(200,['data'=>$this->paymentRequests->build($payment,$asset)->toArray()]);
    }

    private function createCheckoutSession(Request $r):Response {
        if($this->checkoutSessions===null) throw new ApiException(503,'checkout_session_store_unavailable','Checkout session storage is unavailable.');
        $key=$this->requireIdempotencyKey($r);
        $d=$r->json();
        $paymentId=trim((string)($d['payment_id']??''));
        if($paymentId==='') throw new ApiException(422,'missing_field','Missing required field: payment_id');

        $payment=$this->payments->findById($paymentId);
        if($payment===null) throw new ApiException(404,'payment_not_found','Payment not found.');
        $payment=$this->service->refresh($paymentId);
        $asset=$this->assets->find($payment->invoice()->chainCode(),$payment->invoice()->tokenCode());
        if($asset===null) throw new ApiException(409,'asset_configuration_unavailable','The payment asset is no longer configured.');

        $label=$this->checkoutText($d,'label',80);
        $message=$this->checkoutText($d,'message',160);
        $memo=$this->checkoutText($d,'memo',100);
        $ttl=$this->config->checkoutSessionTtlSeconds;
        if(array_key_exists('ttl_seconds',$d)) {
            if(!is_int($d['ttl_seconds'])&&!(is_string($d['ttl_seconds'])&&ctype_digit($d['ttl_seconds']))) {
                throw new ApiException(422,'invalid_field','ttl_seconds must be an integer.');
            }
            $ttl=(int)$d['ttl_seconds'];
            if($ttl<1||$ttl>86400) throw new ApiException(422,'invalid_field','ttl_seconds must be between 1 and 86400.');
        }

        $preview=$this->paymentRequests->build($payment,$asset,$label,$message,$memo);
        if(!$preview->payable) throw new ApiException(409,'payment_not_payable','Payment cannot open a checkout session from its current state.');

        $now=$this->clock->now();
        $expires=$now->modify('+'.$ttl.' seconds');
        $paymentExpiry=$payment->invoice()->effectiveExpiresAt();
        if($paymentExpiry!==null) {
            if($paymentExpiry<=$now) throw new ApiException(409,'payment_expired','Payment deadline has passed.');
            if($paymentExpiry<$expires)$expires=$paymentExpiry;
        }

        $normalized=[
            'payment_id'=>$paymentId,'label'=>$label,'message'=>$message,'memo'=>$memo,
            'expires_at'=>$expires->format(DATE_ATOM),
        ];
        $hash=hash('sha256',json_encode($normalized,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));

        return $this->locks->synchronized('checkout-idempotency:'.$key,function()use($key,$hash,$normalized,$payment,$asset,$now,$expires):Response{
            $existing=$this->checkoutSessions?->findByIdempotencyKey($key);
            if($existing!==null) {
                if(!hash_equals($existing['request_hash'],$hash)) throw new ApiException(409,'idempotency_conflict','This Idempotency-Key was already used with a different checkout request.');
                return Response::json(200,[
                    'data'=>CheckoutSessionView::from($existing['session'],$payment,$asset,$this->paymentRequests,$this->clock->now(),true),
                    'meta'=>['idempotent_replay'=>true],
                ]);
            }

            $session=new CheckoutSession(
                IdGenerator::checkout(),IdGenerator::publicToken(),$normalized['payment_id'],
                $normalized['label'],$normalized['message'],$normalized['memo'],$now,$expires
            );
            $this->checkoutSessions?->save($session,$key,$hash);
            return Response::json(201,[
                'data'=>CheckoutSessionView::from($session,$payment,$asset,$this->paymentRequests,$this->clock->now(),true),
                'meta'=>['idempotent_replay'=>false],
            ]);
        });
    }

    private function getCheckoutSession(string $id):Response {
        if($this->checkoutSessions===null) throw new ApiException(503,'checkout_session_store_unavailable','Checkout session storage is unavailable.');
        $session=$this->checkoutSessions->findById($id);
        if($session===null) throw new ApiException(404,'checkout_session_not_found','Checkout session not found.');
        [$payment,$asset]=$this->checkoutPaymentAndAsset($session);
        return Response::json(200,['data'=>CheckoutSessionView::from($session,$payment,$asset,$this->paymentRequests,$this->clock->now(),true)]);
    }

    private function getBrowserCheckoutSession(string $token):Response {
        if($this->checkoutSessions===null) throw new ApiException(503,'checkout_session_store_unavailable','Checkout session storage is unavailable.');
        if($this->checkoutSessions->findByPublicToken($token)===null) {
            throw new ApiException(404,'checkout_session_not_found','Checkout session not found.');
        }
        return Response::html(200,BrowserCheckoutRenderer::render(),[
            'Cache-Control'=>'no-store, max-age=0',
            'Referrer-Policy'=>'no-referrer',
            'X-Content-Type-Options'=>'nosniff',
            'X-Frame-Options'=>'DENY',
            'Permissions-Policy'=>'camera=(), microphone=(), geolocation=(), payment=()',
            'Content-Security-Policy'=>"default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; img-src 'self' data:; font-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
        ]);
    }

    private function getPublicCheckoutSession(string $token):Response {
        if($this->checkoutSessions===null) throw new ApiException(503,'checkout_session_store_unavailable','Checkout session storage is unavailable.');
        $session=$this->checkoutSessions->findByPublicToken($token);
        if($session===null) throw new ApiException(404,'checkout_session_not_found','Checkout session not found.');
        [$payment,$asset]=$this->checkoutPaymentAndAsset($session);
        return Response::json(
            200,
            ['data'=>CheckoutSessionView::from($session,$payment,$asset,$this->paymentRequests,$this->clock->now(),false)],
            [
                'Cache-Control'=>'no-store, max-age=0',
                'Referrer-Policy'=>'no-referrer',
                'X-Content-Type-Options'=>'nosniff',
            ]
        );
    }

    private function checkoutPaymentAndAsset(CheckoutSession $session):array {
        $payment=$this->payments->findById($session->paymentId);
        if($payment===null) throw new ApiException(404,'payment_not_found','Checkout payment no longer exists.');
        $payment=$this->service->refresh($payment->id());
        $asset=$this->assets->find($payment->invoice()->chainCode(),$payment->invoice()->tokenCode());
        if($asset===null) throw new ApiException(409,'asset_configuration_unavailable','The checkout payment asset is no longer configured.');
        return [$payment,$asset];
    }

    private function checkoutText(array $d,string $field,int $max):?string {
        if(!array_key_exists($field,$d)||$d[$field]===null)return null;
        $value=trim((string)$d[$field]);
        if($value==='')return null;
        if(strlen($value)>$max)throw new ApiException(422,'invalid_field',$field.' is too long.');
        return $value;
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
        $address=$this->assets->normalizeReceiver($asset,(string)$d['address']);
        if($address==='') throw new ApiException(422,'invalid_receiver_address','address is invalid for the selected chain.');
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

    private function receivingAddressDerivationSources():Response {
        if($this->receivingReplenisher===null) {
            return Response::json(200,['data'=>[]]);
        }
        return Response::json(200,['data'=>$this->receivingReplenisher->status()]);
    }

    private function deriveReceivingAddresses(Request $r):Response {
        if($this->receivingReplenisher===null) {
            throw new ApiException(503,'receiving_derivation_unavailable','Watch-only receiving-address derivation is unavailable.');
        }
        $d=$r->json();
        foreach(['chain','asset'] as $field) {
            if(!array_key_exists($field,$d)||trim((string)$d[$field])==='') {
                throw new ApiException(422,'missing_field','Missing required field: '.$field);
            }
        }
        $count=$d['count']??20;
        if(!is_int($count)&&!(is_string($count)&&ctype_digit($count))) {
            throw new ApiException(422,'invalid_field','count must be an integer between 1 and 100.');
        }
        try {
            $result=$this->receivingReplenisher->replenish(
                strtoupper(trim((string)$d['chain'])),
                strtoupper(trim((string)$d['asset'])),
                (int)$count
            );
        } catch(ReceivingAddressDerivationException $e) {
            $status=match($e->reason) {
                'source_unavailable','invalid_count','private_keys_forbidden','descriptor_not_ranged',
                'descriptor_unsolvable','multipath_not_supported','invalid_descriptor' => 422,
                'descriptor_changed','cursor_conflict','derivation_busy','index_exhausted' => 409,
                default => 503,
            };
            throw new ApiException($status,'receiving_derivation_'.$e->reason,$e->getMessage());
        }
        return Response::json(201,['data'=>$result]);
    }

    private function bulkRegisterReceivingAddresses(Request $r):Response {
        if($this->receivingAddresses===null) throw new ApiException(503,'receiving_address_store_unavailable','Receiving-address inventory is unavailable.');
        $d=$r->json();
        foreach(['chain','asset','addresses'] as $field) {
            if(!array_key_exists($field,$d)) throw new ApiException(422,'missing_field','Missing required field: '.$field);
        }
        $chain=strtoupper(trim((string)$d['chain']));
        $assetCode=strtoupper(trim((string)$d['asset']));
        $asset=$this->assets->find($chain,$assetCode);
        if($asset===null) throw new ApiException(422,'unsupported_asset','The requested chain/asset pair is not enabled.');
        if(!is_array($d['addresses'])||!array_is_list($d['addresses'])||count($d['addresses'])<1||count($d['addresses'])>1000) {
            throw new ApiException(422,'invalid_field','addresses must be a JSON array containing 1 to 1000 entries.');
        }

        $entries=[];$seen=[];
        foreach($d['addresses'] as $index=>$entry) {
            if(!is_array($entry)||array_is_list($entry)) throw new ApiException(422,'invalid_field','addresses['.$index.'] must be an object.');
            $rawAddress=trim((string)($entry['address']??''));
            if($rawAddress==='') throw new ApiException(422,'missing_field','addresses['.$index.'].address is required.');
            $address=$this->assets->normalizeReceiver($asset,$rawAddress);
            if($address==='') {
                throw new ApiException(422,'invalid_receiver_address','addresses['.$index.'].address is invalid for the selected chain.');
            }
            $label=array_key_exists('label',$entry)&&$entry['label']!==null?trim((string)$entry['label']):null;
            if($label!==null&&strlen($label)>100) throw new ApiException(422,'invalid_field','addresses['.$index.'].label is too long.');
            $dedupeKey=$address;
            if(isset($seen[$dedupeKey])) throw new ApiException(422,'duplicate_address','The bulk request contains a duplicate receiving address.');
            $seen[$dedupeKey]=true;
            $entries[]=['address'=>$address,'label'=>$label];
        }

        $result=$this->receivingAddresses->registerMany(
            $asset->chainCode(),$asset->assetCode(),$asset->networkCode(),$entries,$this->clock->now()
        );
        $inventory=$this->inventoryStatus($asset->chainCode(),$asset->assetCode(),$asset->networkCode());
        return Response::json(201,['data'=>[
            'chain'=>$asset->chainCode(),'asset'=>$asset->assetCode(),'network'=>$asset->networkCode(),
            'requested'=>count($entries),'created'=>$result['created'],'existing'=>$result['existing'],
            'inventory'=>$inventory,'addresses'=>$result['rows'],
        ]]);
    }

    private function receivingAddressSummary():Response {
        if($this->receivingAddresses===null) throw new ApiException(503,'receiving_address_store_unavailable','Receiving-address inventory is unavailable.');
        $rows=[];
        foreach($this->receivingAddresses->summaries() as $summary) {
            $rows[]=$this->inventoryStatus(
                (string)$summary['chain'],(string)$summary['asset'],(string)$summary['network'],$summary
            );
        }
        return Response::json(200,['data'=>$rows]);
    }

    private function exportReceivingAddresses():Response {
        if($this->receivingAddresses===null) throw new ApiException(503,'receiving_address_store_unavailable','Receiving-address inventory is unavailable.');
        $addresses=$this->receivingAddresses->all(5000);
        $total=0;foreach($this->receivingAddresses->summaries() as $summary)$total+=(int)$summary['total'];
        return Response::json(200,['data'=>[
            'version'=>1,
            'exported_at'=>$this->clock->now()->format(DATE_ATOM),
            'exported_count'=>count($addresses),'total_count'=>$total,'truncated'=>count($addresses)<$total,
            'note'=>'Audit snapshot only. Bulk import accepts only public address/label entries and never restores assigned/retired state.',
            'addresses'=>$addresses,
        ]]);
    }

    private function inventoryStatus(string $chain,string $asset,string $network,?array $counts=null):array {
        if($this->receivingAddresses===null) throw new ApiException(503,'receiving_address_store_unavailable','Receiving-address inventory is unavailable.');
        $counts ??= $this->receivingAddresses->counts($chain,$asset,$network);
        $threshold=$this->config->receivingAddressLowThresholdFor($chain,$asset);
        return [
            'chain'=>strtoupper($chain),'asset'=>strtoupper($asset),'network'=>$network,
            'available'=>(int)($counts['available']??0),'assigned'=>(int)($counts['assigned']??0),
            'retired'=>(int)($counts['retired']??0),'total'=>(int)($counts['total']??0),
            'low_threshold'=>$threshold,'alerts_enabled'=>$threshold>0,
            'low'=>$threshold>0&&((int)($counts['available']??0))<=$threshold,
        ];
    }

    private function emitReceivingAddressInventoryAlert(string $chain,string $asset,string $network):void {
        if($this->receivingAddresses===null||$this->events===null)return;
        $threshold=$this->config->receivingAddressLowThresholdFor($chain,$asset);
        if($threshold<=0)return;
        $counts=$this->receivingAddresses->counts($chain,$asset,$network);
        $available=(int)$counts['available'];
        $eventName=null;
        if($available===0)$eventName='receiving_address.inventory_depleted';
        elseif($available===$threshold)$eventName='receiving_address.inventory_low';
        if($eventName===null)return;

        try {
            $this->events->publish(new DomainEvent($eventName,[
                'chain'=>strtoupper($chain),'asset'=>strtoupper($asset),'network'=>$network,
                'available'=>$available,'assigned'=>(int)$counts['assigned'],'retired'=>(int)$counts['retired'],
                'total'=>(int)$counts['total'],'low_threshold'=>$threshold,
            ],$this->clock->now()));
        } catch(\Throwable $e) {
            // Inventory alerts are operational telemetry. They must never make
            // payment creation fail after an address has already been reserved.
        }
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
    private function paymentMatchesCreateRequest(\CryptoPaymentCore\Domain\Payment\Payment $payment,array $normalized):bool {
        if($payment->externalReference()!==(string)$normalized['external_reference'])return false;
        $invoice=$payment->invoice();

        if(
            $invoice->chainCode()!==(string)$normalized['chain']
            ||$invoice->tokenCode()!==(string)$normalized['token']
            ||$invoice->expectedAmount()->decimals()!==(int)$normalized['token_decimals']
            ||$invoice->expectedAmount()->raw()!==(string)$normalized['expected_amount_raw']
            ||$invoice->fiatCurrency()!==(string)$normalized['fiat_currency']
            ||$invoice->fiatAmount()!==(string)$normalized['fiat_amount']
            ||$invoice->quoteId()!==$normalized['quote_id']
            ||$invoice->allowPartial()!==(bool)$normalized['payment_policy']['allow_partial']
            ||$invoice->acceptLatePayment()!==(bool)$normalized['payment_policy']['accept_late_payment']
            ||$invoice->trackOverpayment()!==(bool)$normalized['payment_policy']['track_overpayment']
            ||$invoice->minPartialAmountRaw()!==$normalized['payment_policy']['min_partial_amount_raw']
            ||$invoice->gracePeriodSeconds()!==(int)$normalized['payment_policy']['grace_period_seconds']
        )return false;

        $existingExpires=null;
        if($invoice->expiresAt()!==null) {
            $existingExpires=$invoice->expiresAt()->getTimestamp()-$invoice->createdAt()->getTimestamp();
        }
        if($existingExpires!==$normalized['payment_policy']['expires_in_seconds'])return false;

        $asset=$this->assets->find($invoice->chainCode(),$invoice->tokenCode());
        if($asset===null)return false;
        if($invoice->assetFingerprint()!==null&&!hash_equals($invoice->assetFingerprint(),$asset->fingerprint()))return false;

        $canonicalReceiver=$this->assets->normalizeReceiver($asset,$invoice->receiverAddress());
        if($canonicalReceiver==='')return false;

        $assignment=$this->receivingAddresses?->findByPaymentId($payment->id());
        $existingMode=$assignment!==null?'inventory':'direct';
        if($existingMode!==(string)$normalized['receiver_mode'])return false;

        if($existingMode==='direct') {
            return hash_equals($canonicalReceiver,(string)$normalized['receiver_address']);
        }

        $assignedCanonical=$this->assets->normalizeReceiver($asset,(string)($assignment['address']??''));
        return $assignedCanonical!==''&&hash_equals($canonicalReceiver,$assignedCanonical);
    }

    private function requireIdempotencyKey(Request $r):string {
        $key=$r->header('Idempotency-Key');
        if($key===''||strlen($key)>200||!preg_match('/^[A-Za-z0-9._:-]+$/',$key)) {
            throw new ApiException(400,'invalid_idempotency_key','A valid Idempotency-Key header is required.');
        }
        return $key;
    }

    /** @return array{0:string,1:string} */
    private function resolveAssetIdentity(array $d):array {
        $assetField=trim((string)($d['asset']??''));
        $legacy=trim((string)($d['token']??''));
        if($assetField===''&&$legacy==='') throw new ApiException(422,'missing_field','Missing required field: asset');
        if($assetField!==''&&$legacy!==''&&strtoupper($assetField)!==strtoupper($legacy)) {
            throw new ApiException(422,'asset_alias_conflict','asset and legacy token fields must identify the same asset.');
        }
        return [strtoupper(trim((string)($d['chain']??''))),strtoupper($assetField!==''?$assetField:$legacy)];
    }

}
