<?php
namespace CryptoPaymentRuntime\Config;

use CryptoPaymentRuntime\Http\OutboundHttpPolicy;

final class RuntimeConfig {
    public function __construct(
        public readonly string $databasePath,
        public readonly string $lockDirectory,
        public readonly string $apiKey,
        public readonly bool $allowInsecureDev,
        public readonly string $tronApiBase,
        public readonly string $tronApiKey,
        public readonly string $tronUsdtContract,
        public readonly string $webhookUrl,
        public readonly string $webhookSecret,
        public readonly int $webhookTimeoutSeconds = 10,
        public readonly array $evmAssets = array(),
        public readonly array $solanaAssets = array(),
        public readonly array $bitcoinAssets = array(),
        public readonly array $rateProviders = array(),
        public readonly int $quoteMinimumSources = 2,
        public readonly int $quoteMaxDeviationBps = 300,
        public readonly int $quoteTtlSeconds = 120,
        public readonly int $quoteSpreadBps = 0,
        public readonly int $checkoutSessionTtlSeconds = 900,
        public readonly int $receivingAddressLowThreshold = 0,
        public readonly array $receivingAddressLowThresholds = array(),
        public readonly array $evmPresets = array()
    ) {}

    public static function fromEnvironment(?string $root = null): self {
        $root ??= dirname(__DIR__, 3);
        $var = $root . '/runtime/var';
        $bool = static fn(string $name, bool $default = false): bool => in_array(strtolower((string) (getenv($name) ?: ($default ? '1' : '0'))), ['1','true','yes','on'], true);
        $evmAssets = array();
        $evmRaw = trim((string) (getenv('CPC_EVM_ASSETS_JSON') ?: ''));
        if ($evmRaw !== '') {
            try {
                $decoded = json_decode($evmRaw, true, 64, JSON_THROW_ON_ERROR);
            } catch (\Throwable $e) {
                throw new \RuntimeException('CPC_EVM_ASSETS_JSON must be valid JSON.');
            }
            if (!is_array($decoded) || !array_is_list($decoded)) {
                throw new \RuntimeException('CPC_EVM_ASSETS_JSON must be a JSON array.');
            }
            $evmAssets = $decoded;
        }
        $evmPresets = array();
        $evmPresetRaw = trim((string) (getenv('CPC_EVM_PRESETS_JSON') ?: ''));
        if ($evmPresetRaw !== '') {
            try {
                $decoded = json_decode($evmPresetRaw, true, 64, JSON_THROW_ON_ERROR);
            } catch (\Throwable $e) {
                throw new \RuntimeException('CPC_EVM_PRESETS_JSON must be valid JSON.');
            }
            if (!is_array($decoded) || !array_is_list($decoded)) {
                throw new \RuntimeException('CPC_EVM_PRESETS_JSON must be a JSON array.');
            }
            $evmPresets = $decoded;
        }

        $solanaAssets = array();
        $solanaRaw = trim((string) (getenv('CPC_SOLANA_ASSETS_JSON') ?: ''));
        if ($solanaRaw !== '') {
            try {
                $decoded = json_decode($solanaRaw, true, 64, JSON_THROW_ON_ERROR);
            } catch (\Throwable $e) {
                throw new \RuntimeException('CPC_SOLANA_ASSETS_JSON must be valid JSON.');
            }
            if (!is_array($decoded) || !array_is_list($decoded)) {
                throw new \RuntimeException('CPC_SOLANA_ASSETS_JSON must be a JSON array.');
            }
            $solanaAssets = $decoded;
        }

        $bitcoinAssets = array();
        $bitcoinRaw = trim((string) (getenv('CPC_BITCOIN_ASSETS_JSON') ?: ''));
        if ($bitcoinRaw !== '') {
            try {
                $decoded = json_decode($bitcoinRaw, true, 64, JSON_THROW_ON_ERROR);
            } catch (\Throwable $e) {
                throw new \RuntimeException('CPC_BITCOIN_ASSETS_JSON must be valid JSON.');
            }
            if (!is_array($decoded) || !array_is_list($decoded)) {
                throw new \RuntimeException('CPC_BITCOIN_ASSETS_JSON must be a JSON array.');
            }
            $bitcoinAssets = $decoded;
        }

        $rateProviders = array();
        $rateRaw = trim((string) (getenv('CPC_RATE_PROVIDERS_JSON') ?: ''));
        if ($rateRaw !== '') {
            try {
                $decoded = json_decode($rateRaw, true, 64, JSON_THROW_ON_ERROR);
            } catch (\Throwable $e) {
                throw new \RuntimeException('CPC_RATE_PROVIDERS_JSON must be valid JSON.');
            }
            if (!is_array($decoded) || !array_is_list($decoded)) {
                throw new \RuntimeException('CPC_RATE_PROVIDERS_JSON must be a JSON array.');
            }
            $rateProviders = $decoded;
        }

        $receivingThresholds = array();
        $receivingThresholdsRaw = trim((string) (getenv('CPC_RECEIVING_ADDRESS_LOW_THRESHOLDS_JSON') ?: ''));
        if ($receivingThresholdsRaw !== '') {
            try {
                $decoded = json_decode($receivingThresholdsRaw, true, 64, JSON_THROW_ON_ERROR);
            } catch (\Throwable $e) {
                throw new \RuntimeException('CPC_RECEIVING_ADDRESS_LOW_THRESHOLDS_JSON must be valid JSON.');
            }
            if (!is_array($decoded) || array_is_list($decoded)) {
                throw new \RuntimeException('CPC_RECEIVING_ADDRESS_LOW_THRESHOLDS_JSON must be a JSON object.');
            }
            foreach ($decoded as $key=>$value) {
                $canonical=strtoupper(trim((string)$key));
                if(!preg_match('/^[A-Z0-9._-]{1,64}:[A-Z0-9._-]{1,64}$/',$canonical)) {
                    throw new \RuntimeException('Receiving-address threshold keys must use CHAIN:ASSET.');
                }
                if(!is_int($value)&&!(is_string($value)&&ctype_digit($value))) {
                    throw new \RuntimeException('Receiving-address thresholds must be non-negative integers.');
                }
                $receivingThresholds[$canonical]=(int)$value;
            }
        }
        $receivingLowRaw=getenv('CPC_RECEIVING_ADDRESS_LOW_THRESHOLD');
        if($receivingLowRaw===false||$receivingLowRaw==='') {
            $receivingLowDefault=0;
        } else {
            $receivingLowText=trim((string)$receivingLowRaw);
            if(!ctype_digit($receivingLowText)) {
                throw new \RuntimeException('CPC_RECEIVING_ADDRESS_LOW_THRESHOLD must be a non-negative integer.');
            }
            $receivingLowDefault=(int)$receivingLowText;
        }

        return new self(
            getenv('CPC_DATABASE_PATH') ?: $var . '/payments.sqlite',
            getenv('CPC_LOCK_DIR') ?: $var . '/locks',
            trim((string) (getenv('CPC_API_KEY') ?: '')),
            $bool('CPC_ALLOW_INSECURE_DEV', false),
            rtrim((string) (getenv('CPC_TRON_API_BASE') ?: 'https://api.trongrid.io'), '/'),
            trim((string) (getenv('CPC_TRON_API_KEY') ?: '')),
            trim((string) (getenv('CPC_TRON_USDT_CONTRACT') ?: 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t')),
            trim((string) (getenv('CPC_WEBHOOK_URL') ?: '')),
            trim((string) (getenv('CPC_WEBHOOK_SECRET') ?: '')),
            max(1, (int) (getenv('CPC_WEBHOOK_TIMEOUT_SECONDS') ?: 10)),
            $evmAssets,
            $solanaAssets,
            $bitcoinAssets,
            $rateProviders,
            (int) (getenv('CPC_QUOTE_MIN_SOURCES') ?: 2),
            (int) (getenv('CPC_QUOTE_MAX_DEVIATION_BPS') ?: 300),
            (int) (getenv('CPC_QUOTE_TTL_SECONDS') ?: 120),
            (int) (getenv('CPC_QUOTE_SPREAD_BPS') ?: 0),
            (int) (getenv('CPC_CHECKOUT_SESSION_TTL_SECONDS') ?: 900),
            $receivingLowDefault,
            $receivingThresholds,
            $evmPresets
        );
    }

    public function assertSafe(): void {
        if ($this->apiKey === '' && !$this->allowInsecureDev) {
            throw new \RuntimeException('CPC_API_KEY is required unless CPC_ALLOW_INSECURE_DEV=1 is explicitly set.');
        }
        if ($this->apiKey === 'replace-with-a-long-random-secret') {
            throw new \RuntimeException('Replace the example CPC_API_KEY before running the service.');
        }
        if ($this->apiKey !== '' && strlen($this->apiKey) < 24) {
            throw new \RuntimeException('CPC_API_KEY must be at least 24 characters.');
        }
        if ($this->webhookUrl !== '') {
            try {
                OutboundHttpPolicy::assertUrl($this->webhookUrl,'CPC_WEBHOOK_URL');
            } catch (\InvalidArgumentException $e) {
                throw new \RuntimeException($e->getMessage());
            }
            if ($this->webhookSecret === '') {
                throw new \RuntimeException('CPC_WEBHOOK_SECRET is required when CPC_WEBHOOK_URL is configured.');
            }
        }
        if ($this->webhookSecret !== '' && strlen($this->webhookSecret) < 24) {
            throw new \RuntimeException('CPC_WEBHOOK_SECRET must be at least 24 characters.');
        }
        if ($this->quoteMinimumSources < 1 || $this->quoteMinimumSources > 20) {
            throw new \RuntimeException('CPC_QUOTE_MIN_SOURCES must be between 1 and 20.');
        }
        if ($this->quoteMaxDeviationBps < 0 || $this->quoteMaxDeviationBps > 5000) {
            throw new \RuntimeException('CPC_QUOTE_MAX_DEVIATION_BPS must be between 0 and 5000.');
        }
        if ($this->quoteTtlSeconds < 1 || $this->quoteTtlSeconds > 86400) {
            throw new \RuntimeException('CPC_QUOTE_TTL_SECONDS must be between 1 and 86400.');
        }
        if ($this->quoteSpreadBps < 0 || $this->quoteSpreadBps > 1000) {
            throw new \RuntimeException('CPC_QUOTE_SPREAD_BPS must be between 0 and 1000.');
        }
        if ($this->checkoutSessionTtlSeconds < 1 || $this->checkoutSessionTtlSeconds > 86400) {
            throw new \RuntimeException('CPC_CHECKOUT_SESSION_TTL_SECONDS must be between 1 and 86400.');
        }
        if ($this->receivingAddressLowThreshold < 0 || $this->receivingAddressLowThreshold > 1000000) {
            throw new \RuntimeException('CPC_RECEIVING_ADDRESS_LOW_THRESHOLD must be between 0 and 1000000.');
        }
        foreach($this->receivingAddressLowThresholds as $key=>$value) {
            if(!is_int($value)||$value<0||$value>1000000) {
                throw new \RuntimeException('Receiving-address threshold overrides must be integers between 0 and 1000000.');
            }
            if(!preg_match('/^[A-Z0-9._-]{1,64}:[A-Z0-9._-]{1,64}$/',(string)$key)) {
                throw new \RuntimeException('Receiving-address threshold override keys must use CHAIN:ASSET.');
            }
        }
    }

    public function receivingAddressLowThresholdFor(string $chainCode,string $assetCode):int {
        $key=strtoupper(trim($chainCode)).':'.strtoupper(trim($assetCode));
        return (int)($this->receivingAddressLowThresholds[$key]??$this->receivingAddressLowThreshold);
    }
}
