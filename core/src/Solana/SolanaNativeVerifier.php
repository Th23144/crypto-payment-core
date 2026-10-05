<?php
namespace CryptoPaymentCore\Solana;

use CryptoPaymentCore\Chain\ChainVerifier;
use CryptoPaymentCore\Chain\VerificationRequest;
use CryptoPaymentCore\Chain\VerificationResult;
use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Support\DecimalInteger;

final class SolanaNativeVerifier implements ChainVerifier {
    /** @var list<SolanaJsonRpcClient> */
    private readonly array $providers;

    public function __construct(HttpClient $http, private readonly SolanaNetworkConfig $config) {
        if ($config->mint !== null) {
            throw new \InvalidArgumentException('SOL native verifier must not define an SPL mint.');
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

        $instructions = self::instructions($loaded['transaction']);
        $sawTransfer = false;
        $total = '0';
        $firstFrom = '';

        foreach ($instructions as $instruction) {
            if (!is_array($instruction)) continue;
            $program = strtolower((string) ($instruction['program'] ?? ''));
            $parsed = $instruction['parsed'] ?? null;
            if ($program !== 'system' || !is_array($parsed) || strtolower((string) ($parsed['type'] ?? '')) !== 'transfer') {
                continue;
            }
            $sawTransfer = true;
            $info = $parsed['info'] ?? null;
            if (!is_array($info)) continue;

            if (AddressCodec::normalize((string) ($info['destination'] ?? '')) !== $receiver) {
                continue;
            }
            $lamports = preg_replace('/[^0-9]/', '', (string) ($info['lamports'] ?? '')) ?? '';
            if ($lamports === '') {
                return VerificationResult::fromArray(array('ok'=>false,'code'=>'amount_parse_failed'));
            }
            $total = DecimalInteger::add($total, $lamports);
            if ($firstFrom === '') {
                $firstFrom = AddressCodec::normalize((string) ($info['source'] ?? ''));
            }
        }

        if (!$sawTransfer) {
            return VerificationResult::fromArray(array('ok'=>false,'code'=>'no_transfer_event'));
        }
        if ($total === '0') {
            return VerificationResult::fromArray(array('ok'=>false,'code'=>'receiver_mismatch'));
        }
        if (DecimalInteger::compare($total, $request->expectedAmountRaw) < 0) {
            return VerificationResult::fromArray(array('ok'=>false,'code'=>'amount_too_low','amount_raw'=>$total));
        }

        return VerificationResult::fromArray(array(
            'ok'=>true,
            'amount_raw'=>$total,
            'from_address'=>$firstFrom,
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

    private static function instructions(array $tx): array {
        $out = array();
        $top = $tx['transaction']['message']['instructions'] ?? array();
        if (is_array($top)) {
            foreach ($top as $instruction) $out[] = $instruction;
        }
        $innerGroups = $tx['meta']['innerInstructions'] ?? array();
        if (is_array($innerGroups)) {
            foreach ($innerGroups as $group) {
                if (!is_array($group) || !isset($group['instructions']) || !is_array($group['instructions'])) continue;
                foreach ($group['instructions'] as $instruction) $out[] = $instruction;
            }
        }
        return $out;
    }
}
