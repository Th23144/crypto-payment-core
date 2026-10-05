<?php
namespace CryptoPaymentCore\Bitcoin;

use CryptoPaymentCore\Chain\ChainVerifier;
use CryptoPaymentCore\Chain\ConfirmationCountPolicy;
use CryptoPaymentCore\Chain\VerificationRequest;
use CryptoPaymentCore\Chain\VerificationResult;
use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Http\HttpClientException;
use CryptoPaymentCore\Support\DecimalInteger;

final class BitcoinUtxoVerifier implements ChainVerifier {
    /** @var list<BitcoinJsonRpcClient> */
    private readonly array $providers;
    private readonly ConfirmationCountPolicy $finality;

    public function __construct(HttpClient $http, private readonly BitcoinNetworkConfig $config) {
        $this->providers=array_map(
            fn(array $provider):BitcoinJsonRpcClient=>new BitcoinJsonRpcClient($http,$provider),
            $config->providers
        );
        $this->finality=new ConfirmationCountPolicy($config->minimumConfirmations);
    }

    public function verify(VerificationRequest $request): VerificationResult {
        $txid=TransactionReference::normalize($request->transactionHash);
        $receiver=AddressCodec::normalize($request->receiverAddress,$this->config->addressNetwork);
        if($txid==='')return VerificationResult::fromArray(array('ok'=>false,'code'=>'invalid_format'));
        if($receiver==='')return VerificationResult::fromArray(array('ok'=>false,'code'=>'config_receiver_invalid'));

        return BitcoinProviderFailover::verify(
            $this->providers,
            fn(BitcoinJsonRpcClient $rpc):VerificationResult=>$this->verifyAgainst($rpc,$request,$txid,$receiver)
        );
    }

    private function verifyAgainst(BitcoinJsonRpcClient $rpc, VerificationRequest $request, string $txid, string $receiver): VerificationResult {
        try {
            $chain=$rpc->call('getblockchaininfo',array());
            if(!is_array($chain)||strtolower((string)($chain['chain']??''))!==$this->config->expectedChain){
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'provider_network_mismatch'));
            }

            try {
                $tx=$rpc->call('getrawtransaction',array($txid,true));
            } catch(BitcoinRpcException $e) {
                if($e->rpcCode===-5)return VerificationResult::fromArray(array('ok'=>false,'code'=>'not_found_or_unconfirmed'));
                throw $e;
            }
            if(!is_array($tx))return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_invalid_response'));
            $providerTxid=TransactionReference::normalize((string)($tx['txid']??''));
            if($providerTxid===''||!hash_equals($txid,$providerTxid)){
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_invalid_response'));
            }

            $blockHash=TransactionReference::normalize((string)($tx['blockhash']??''));
            if($blockHash==='')return VerificationResult::fromArray(array('ok'=>false,'code'=>'not_found_or_unconfirmed'));

            $header=$rpc->call('getblockheader',array($blockHash,true));
            if(!is_array($header))return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_invalid_response'));
            $headerHash=TransactionReference::normalize((string)($header['hash']??$blockHash));
            if($headerHash===''||!hash_equals($blockHash,$headerHash)){
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_reorg_or_inconsistent_view'));
            }

            $txConfirmations=(int)($tx['confirmations']??0);
            $headerConfirmations=(int)($header['confirmations']??$txConfirmations);
            $confirmations=min($txConfirmations,$headerConfirmations);
            $assessment=$this->finality->assess($confirmations);
            if(empty($assessment['ok']))return VerificationResult::fromArray($assessment);

            $blockTime=(int)($header['time']??($tx['blocktime']??0));
            if($blockTime<=0)return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_invalid_response'));
            if($request->invoiceCreatedAtUtc){
                $created=strtotime($request->invoiceCreatedAtUtc.' UTC');
                if($created&&$blockTime<($created-300))return VerificationResult::fromArray(array('ok'=>false,'code'=>'old_transaction'));
            }

            $total='0';$sawStandardOutput=false;
            foreach(($tx['vout']??array()) as $vout){
                if(!is_array($vout))continue;
                $script=$vout['scriptPubKey']??null;
                if(!is_array($script))continue;
                $addresses=array();
                if(isset($script['address']))$addresses[]=(string)$script['address'];
                if(isset($script['addresses'])&&is_array($script['addresses']))foreach($script['addresses'] as $a)$addresses[]=(string)$a;
                if(!$addresses)continue;
                $sawStandardOutput=true;

                $matches=false;
                foreach($addresses as $candidate){
                    $normalized=AddressCodec::normalize($candidate,$this->config->addressNetwork);
                    if($normalized!==''&&hash_equals($receiver,$normalized)){$matches=true;break;}
                }
                if(!$matches)continue;

                $sats=BitcoinAmount::toSatoshis($vout['value']??null);
                if($sats==='')return VerificationResult::fromArray(array('ok'=>false,'code'=>'amount_parse_failed'));
                $total=DecimalInteger::add($total,$sats);
            }

            if(!$sawStandardOutput)return VerificationResult::fromArray(array('ok'=>false,'code'=>'no_transfer_event'));
            if($total==='0')return VerificationResult::fromArray(array('ok'=>false,'code'=>'receiver_mismatch'));
            if(DecimalInteger::compare($total,$request->expectedAmountRaw)<0){
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'amount_too_low','amount_raw'=>$total));
            }

            return VerificationResult::fromArray(array(
                'ok'=>true,
                'amount_raw'=>$total,
                'from_address'=>'',
                'to_address'=>$receiver,
                'block_number'=>isset($header['height'])?(int)$header['height']:null,
                'block_hash'=>$blockHash,
                'block_timestamp'=>gmdate('Y-m-d H:i:s',$blockTime),
                'confirmations'=>$confirmations,
                'raw_response'=>array('transaction'=>$tx,'block_header'=>$header,'rpc_chain'=>$this->config->expectedChain),
            ));
        } catch(HttpClientException $e) {
            return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_error'));
        } catch(BitcoinRpcException $e) {
            return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_error'));
        } catch(\Throwable $e) {
            return VerificationResult::fromArray(array('ok'=>false,'code'=>'chain_provider_invalid_response'));
        }
    }
}
