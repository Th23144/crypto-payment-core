<?php
namespace CryptoPaymentCore\Tron;

use CryptoPaymentCore\Chain\IncomingTransferCandidate;
use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Contracts\SolidifiedReceiptInspector;
use CryptoPaymentCore\Http\HttpClientException;
use CryptoPaymentCore\Support\DecimalInteger;

/**
 * Read-only TRON solidified-state receipt gate.
 *
 * Requires BOTH the solidified transaction body and its full execution receipt.
 * Enumerates every receipt log. An eligible payment candidate is supported
 * only when exactly one standard Transfer(address,address,uint256) log exists
 * in the entire transaction, from the expected contract, to the expected
 * wallet, for the exact observed sender, raw amount and block timestamp.
 *
 * This verifies a transaction-level fact; it does not assign invoices, claim
 * funds, create payments or authorize settlement.
 */
final class TronSolidifiedReceiptInspector implements SolidifiedReceiptInspector {
    private const TRANSFER_TOPIC = 'ddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';

    public function __construct(
        private readonly HttpClient $http,
        private readonly TronNetworkConfig $config
    ) {}

    /** @return array{status:string,reason:string,block_number:?int,block_time:?string} */
    public function inspect(IncomingTransferCandidate $candidate): array {
        $manual = static fn(string $reason):array => self::decision('manual_review',$reason);
        $retry = static fn(string $reason):array => self::decision('retryable',$reason);
        if ($candidate->chainCode!=='TRON'||$candidate->tokenCode!=='USDT') {
            return $manual('solidified_asset_not_supported');
        }
        $hash=strtolower($candidate->transactionHash);
        $contract=AddressCodec::normalizeToHex($candidate->tokenContractHex);
        $receiver=AddressCodec::normalizeToHex($candidate->toAddress);
        $sender=AddressCodec::normalizeToHex($candidate->fromAddress);
        if (!preg_match('/^[a-f0-9]{64}$/D',$hash)||$contract===''||$receiver===''||$sender===''
            || !hash_equals($contract,$this->config->tokenContractHex)
            || !preg_match('/^[0-9]+$/D',$candidate->amountRaw)
            || preg_match('/^0+$/D',$candidate->amountRaw)
            || $candidate->blockTimestampMilliseconds<=0) {
            return $manual('solidified_candidate_invalid');
        }

        // SolidityNode reads solidified canonical state, unlike latest-head
        // /wallet and TronGrid's eventually indexed account/events history.
        $headers=array('Accept'=>'application/json','Content-Type'=>'application/json');
        if ($this->config->apiKey!=='')$headers['TRON-PRO-API-KEY']=$this->config->apiKey;
        $body=$this->postSolidified('gettransactionbyid',$hash,$headers);
        if($body['error']!==null)return $retry($body['error']);
        $tx=$body['data'];
        if (!isset($tx['txID']) || !is_string($tx['txID'])) {
            return $retry('solidified_transaction_body_pending');
        }
        if (!hash_equals($hash,strtolower($tx['txID']))) {
            return $manual('solidified_transaction_id_mismatch');
        }
        $contracts=$tx['raw_data']['contract']??null;
        if (!is_array($contracts)||!array_is_list($contracts)||count($contracts)!==1
            ||($contracts[0]['type']??null)!=='TriggerSmartContract') {
            return $manual('solidified_unexpected_transaction_type');
        }
        if(isset($tx['ret'])&&is_array($tx['ret'])) {
            foreach($tx['ret'] as $result) {
                if(!is_array($result)||($result['contractRet']??null)!=='SUCCESS') {
                    return $manual('solidified_body_execution_failed');
                }
            }
        }

        $receipt=$this->postSolidified('gettransactioninfobyid',$hash,$headers);
        if($receipt['error']!==null)return $retry($receipt['error']);
        $info=$receipt['data'];
        if (!isset($info['id'])||!is_string($info['id'])) {
            return $retry('solidified_receipt_pending');
        }
        if(!hash_equals($hash,strtolower($info['id']))) {
            return $manual('solidified_receipt_id_mismatch');
        }
        if (($info['result']??null)==='FAILED'
            || ($info['receipt']['result']??null)!=='SUCCESS') {
            return $manual('solidified_contract_execution_not_success');
        }
        $blockNumber=$info['blockNumber']??null;
        $milliseconds=$info['blockTimeStamp']??null;
        if ((!is_int($blockNumber) && !(is_string($blockNumber)&&ctype_digit($blockNumber)))
            || (int)$blockNumber<=0
            || (!is_int($milliseconds) && !(is_string($milliseconds)&&ctype_digit($milliseconds)))
            || (int)$milliseconds<=0) {
            return $retry('solidified_block_metadata_missing');
        }
        if ((int)$milliseconds!==$candidate->blockTimestampMilliseconds) {
            return $manual('solidified_block_time_mismatch');
        }
        $logs=$info['log']??null;
        if(!is_array($logs)||!array_is_list($logs)||count($logs)>2000) {
            return $manual('solidified_receipt_logs_unavailable');
        }
        $transferCount=0;
        $matchCount=0;
        foreach($logs as $log) {
            if(!is_array($log))return $manual('solidified_receipt_log_invalid');
            $topics=$log['topics']??null;
            if(!is_array($topics)||!array_is_list($topics)||count($topics)<1) {
                return $manual('solidified_log_topics_invalid');
            }
            $topic=self::word((string)$topics[0]);
            if($topic===null)return $manual('solidified_log_signature_invalid');
            if($topic!==self::TRANSFER_TOPIC)continue;
            $transferCount++;
            // Reject *all* extra Transfer logs, even from another contract.
            // One transaction hash must never be used to attribute two orders.
            if(count($topics)!==3)return $manual('solidified_transfer_topics_invalid');
            $fromWord=self::word((string)$topics[1]);
            $toWord=self::word((string)$topics[2]);
            $dataWord=self::word((string)($log['data']??''));
            $sourceContract=AddressCodec::normalizeToHex((string)($log['address']??''));
            if($fromWord===null||$toWord===null||$dataWord===null||$sourceContract==='') {
                return $manual('solidified_transfer_log_invalid');
            }
            if (substr($fromWord,0,24)!==str_repeat('0',24)
                || substr($toWord,0,24)!==str_repeat('0',24)) {
                return $manual('solidified_transfer_address_padding_invalid');
            }
            $from=AddressCodec::normalizeToHex(substr($fromWord,24));
            $to=AddressCodec::normalizeToHex(substr($toWord,24));
            $amount=DecimalInteger::fromHex($dataWord);
            if ($amount==='' || $amount==='0')return $manual('solidified_transfer_value_invalid');
            if(hash_equals($contract,$sourceContract)
                && hash_equals($sender,$from)&&hash_equals($receiver,$to)
                && DecimalInteger::compare($amount,$candidate->amountRaw)===0) {
                $matchCount++;
            }
        }
        if($transferCount!==1 || $matchCount!==1) {
            return $manual($transferCount>1?'solidified_multiple_transfer_events':'solidified_single_transfer_mismatch');
        }
        return array(
            'status'=>'solidified_review_only',
            'reason'=>'single_solidified_receipt_transfer_matches_observation',
            'block_number'=>(int)$blockNumber,
            'block_time'=>gmdate('Y-m-d H:i:s',intdiv((int)$milliseconds,1000))
        );
    }

    /** @return array{data:array,error:?string} */
    private function postSolidified(string $endpoint,string $hash,array $headers):array {
        try {
            $response=$this->http->postJson(
                $this->config->apiBase.'/walletsolidity/'.$endpoint,
                array('value'=>$hash),$headers,20
            );
        } catch(HttpClientException $e) {
            return array('data'=>array(),'error'=>'solidified_provider_unavailable');
        }
        if($response->statusCode!==200) {
            return array('data'=>array(),'error'=>'solidified_provider_http_error');
        }
        $payload=json_decode($response->body,true);
        if(!is_array($payload)||array_is_list($payload)||isset($payload['Error'])) {
            return array('data'=>array(),'error'=>'solidified_provider_invalid_response');
        }
        return array('data'=>$payload,'error'=>null);
    }

    private static function word(string $value):?string {
        if(str_starts_with(strtolower($value),'0x'))$value=substr($value,2);
        return preg_match('/^[a-fA-F0-9]{64}$/D',$value)===1?strtolower($value):null;
    }

    private static function decision(string $status,string $reason):array {
        return array('status'=>$status,'reason'=>$reason,'block_number'=>null,'block_time'=>null);
    }
}
