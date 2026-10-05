<?php
namespace CryptoPaymentCore\Solana;

use CryptoPaymentCore\Chain\ChainVerifier;
use CryptoPaymentCore\Chain\VerificationRequest;
use CryptoPaymentCore\Chain\VerificationResult;
use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Support\DecimalInteger;

final class SolanaSplVerifier implements ChainVerifier {
    /** @var list<SolanaJsonRpcClient> */
    private readonly array $providers;

    public function __construct(HttpClient $http, private readonly SolanaNetworkConfig $config) {
        if ($config->mint === null) {
            throw new \InvalidArgumentException('SPL verifier requires a mint.');
        }
        $this->providers = array_map(
            static fn(string $url): SolanaJsonRpcClient => new SolanaJsonRpcClient($http, $url),
            $config->rpcUrls
        );
    }

    public function verify(VerificationRequest $request): VerificationResult {
        $signature = TransactionReference::normalize($request->transactionHash);
        $receiver = AddressCodec::normalize($request->receiverAddress);
        if ($signature === '') {
            return VerificationResult::fromArray(array('ok'=>false,'code'=>'invalid_format'));
        }
        if ($receiver === '') {
            return VerificationResult::fromArray(array('ok'=>false,'code'=>'config_receiver_invalid'));
        }

        return SolanaProviderFailover::verify(
            $this->providers,
            fn(SolanaJsonRpcClient $rpc): VerificationResult => $this->verifyAgainst($rpc, $request, $signature, $receiver)
        );
    }

    private function verifyAgainst(SolanaJsonRpcClient $rpc, VerificationRequest $request, string $signature, string $receiver): VerificationResult {
        $loaded = SolanaVerifierSupport::load($rpc, $this->config, $signature, $request->invoiceCreatedAtUtc);
        if ($loaded instanceof VerificationResult) {
            return $loaded;
        }

        $pre = self::tokenBalances($loaded['transaction']['meta']['preTokenBalances'] ?? array());
        $post = self::tokenBalances($loaded['transaction']['meta']['postTokenBalances'] ?? array());

        $sawMint = false;
        $sawReceiver = false;
        $total = '0';

        foreach ($post as $index => $row) {
            if ($row['mint'] === $this->config->mint) {
                $sawMint = true;
            }
            if ($row['owner'] === $receiver) {
                $sawReceiver = true;
            }
            if ($row['mint'] !== $this->config->mint || $row['owner'] !== $receiver) {
                continue;
            }

            $before = $pre[$index]['amount'] ?? '0';
            $after = $row['amount'];
            if (DecimalInteger::compare($after, $before) <= 0) {
                continue;
            }
            $delta = DecimalInteger::subtract($after, $before);
            if ($delta === '') {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'amount_parse_failed'));
            }
            $total = DecimalInteger::add($total, $delta);
        }

        if (!$sawMint) {
            return VerificationResult::fromArray(array('ok'=>false,'code'=>'wrong_token'));
        }
        if (!$sawReceiver || $total === '0') {
            return VerificationResult::fromArray(array('ok'=>false,'code'=>'receiver_mismatch'));
        }
        if (DecimalInteger::compare($total, $request->expectedAmountRaw) < 0) {
            return VerificationResult::fromArray(array('ok'=>false,'code'=>'amount_too_low','amount_raw'=>$total));
        }

        return VerificationResult::fromArray(array(
            'ok'=>true,
            'amount_raw'=>$total,
            'from_address'=>'',
            'to_address'=>$receiver,
            'block_number'=>$loaded['slot'],
            'block_timestamp'=>gmdate('Y-m-d H:i:s', $loaded['block_time']),
            'confirmation_status'=>$loaded['finality']['confirmation_status'],
            'raw_response'=>array(
                'signature_status'=>$loaded['status'],
                'transaction'=>$loaded['transaction'],
            ),
        ));
    }

    /**
     * @return array<int,array{mint:string,owner:string,amount:string}>
     */
    private static function tokenBalances(mixed $rows): array {
        if (!is_array($rows)) return array();
        $out = array();
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $index = isset($row['accountIndex']) ? (int) $row['accountIndex'] : -1;
            if ($index < 0) continue;
            $mint = AddressCodec::normalize((string) ($row['mint'] ?? ''));
            $owner = AddressCodec::normalize((string) ($row['owner'] ?? ''));
            $amount = preg_replace('/[^0-9]/', '', (string) ($row['uiTokenAmount']['amount'] ?? '')) ?? '';
            if ($mint === '' || $owner === '' || $amount === '') continue;
            $out[$index] = array('mint'=>$mint,'owner'=>$owner,'amount'=>$amount);
        }
        return $out;
    }
}
