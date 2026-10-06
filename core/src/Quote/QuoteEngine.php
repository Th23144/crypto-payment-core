<?php
namespace CryptoPaymentCore\Quote;

use DateTimeImmutable;
use CryptoPaymentCore\Contracts\RateProvider;
use CryptoPaymentCore\Support\DecimalInteger;
use CryptoPaymentCore\Support\DecimalMath;

final class QuoteEngine {
    /** @param list<RateProvider> $providers */
    public function __construct(
        private readonly array $providers,
        private readonly int $minimumSources = 2,
        private readonly int $maxDeviationBps = 300
    ) {
        if ($minimumSources < 1) throw new \InvalidArgumentException('minimumSources must be at least one.');
        if ($maxDeviationBps < 0 || $maxDeviationBps > 5000) {
            throw new \InvalidArgumentException('maxDeviationBps must be between 0 and 5000.');
        }
        foreach ($providers as $provider) {
            if (!$provider instanceof RateProvider) throw new \InvalidArgumentException('Every rate provider must implement RateProvider.');
        }
    }

    public function create(
        string $quoteId,
        string $chainCode,
        string $assetCode,
        int $assetDecimals,
        ?string $assetFingerprint,
        string $fiatCurrency,
        string $fiatAmount,
        DateTimeImmutable $now,
        int $ttlSeconds = 120,
        int $spreadBps = 0
    ): Quote {
        $chainCode = strtoupper(trim($chainCode));
        $assetCode = strtoupper(trim($assetCode));
        $fiatCurrency = strtoupper(trim($fiatCurrency));
        DecimalMath::parse($fiatAmount, 18);
        if ($ttlSeconds < 1 || $ttlSeconds > 86400) {
            throw new \InvalidArgumentException('Quote TTL must be between 1 second and 24 hours.');
        }
        if ($spreadBps < 0 || $spreadBps > 1000) {
            throw new \InvalidArgumentException('Quote spread must be between 0 and 1000 basis points.');
        }
        if (!preg_match('/^[A-Z]{3,8}$/', $fiatCurrency)) {
            throw new \InvalidArgumentException('Invalid fiat currency.');
        }

        $observations = array();
        $rejected = array();
        foreach ($this->providers as $provider) {
            try {
                $observation = $provider->fetch($chainCode, $assetCode, $fiatCurrency, $now);
                if ($observation->providerId !== $provider->id()) {
                    throw new \RuntimeException('Rate provider identity mismatch.');
                }
                $observations[] = $observation;
            } catch (RateProviderFailure $e) {
                $rejected[] = array(
                    'provider'=>$provider->id(),
                    'reason'=>$e->reason,
                );
            } catch (\Throwable $e) {
                $rejected[] = array(
                    'provider'=>$provider->id(),
                    'reason'=>'provider_error',
                );
            }
        }

        if (count($observations) < $this->minimumSources) {
            throw new QuoteUnavailable(array(
                'required_sources'=>$this->minimumSources,
                'successful_sources'=>count($observations),
                'rejected_sources'=>$rejected,
            ));
        }

        $provisional = $this->median($observations);
        $included = array();
        foreach ($observations as $observation) {
            if ($this->withinDeviation($observation->fiatPerAsset, $provisional, $this->maxDeviationBps)) {
                $included[] = $observation;
            } else {
                $rejected[] = array(
                    'provider'=>$observation->providerId,
                    'rate'=>$observation->fiatPerAsset,
                    'reason'=>'outlier',
                );
            }
        }

        if (count($included) < $this->minimumSources) {
            throw new QuoteUnavailable(array(
                'required_sources'=>$this->minimumSources,
                'successful_sources'=>count($observations),
                'included_sources'=>count($included),
                'provisional_median'=>$provisional,
                'rejected_sources'=>$rejected,
            ), 'Rate-provider quorum was lost after outlier filtering.');
        }

        $rate = $this->median($included);
        $baseRaw = DecimalMath::quoteAssetRaw($fiatAmount, $rate, $assetDecimals);
        $expectedRaw = DecimalMath::applyBasisPointsCeil($baseRaw, $spreadBps);

        return new Quote(
            $quoteId,
            $chainCode,
            $assetCode,
            $assetDecimals,
            $assetFingerprint,
            $fiatCurrency,
            $fiatAmount,
            $rate,
            $baseRaw,
            $expectedRaw,
            $spreadBps,
            $now,
            $now->modify('+' . $ttlSeconds . ' seconds'),
            array_map(static fn(RateObservation $o): array => array(
                'provider'=>$o->providerId,
                'rate'=>$o->fiatPerAsset,
                'observed_at'=>$o->observedAt->format(DATE_ATOM),
            ), $included),
            $rejected
        );
    }

    /** @param list<RateObservation> $observations */
    private function median(array $observations): string {
        $parsed = array();
        $scale = 0;
        foreach ($observations as $observation) {
            $p = DecimalMath::parse($observation->fiatPerAsset, 18);
            $parsed[] = $p;
            $scale = max($scale, $p['scale']);
        }

        $values = array_map(
            static fn(array $p): string => DecimalMath::rescaleInteger($p['digits'], $p['scale'], $scale),
            $parsed
        );
        usort($values, static fn(string $a, string $b): int => DecimalInteger::compare($a, $b));
        $count = count($values);
        $middle = intdiv($count, 2);

        if (($count % 2) === 1) {
            return DecimalMath::format($values[$middle], $scale);
        }

        // (a+b)/2 represented exactly by multiplying the sum by 5 and adding
        // one decimal place, avoiding float and precision loss.
        $sum = DecimalInteger::add($values[$middle - 1], $values[$middle]);
        $medianDigits = DecimalInteger::multiplySmall($sum, 5);
        return DecimalMath::format($medianDigits, $scale + 1);
    }

    private function withinDeviation(string $candidate, string $median, int $maxDeviationBps): bool {
        if ($maxDeviationBps === 0) {
            return DecimalMath::format(...array_values(DecimalMath::parse($candidate))) ===
                DecimalMath::format(...array_values(DecimalMath::parse($median)));
        }

        $a = DecimalMath::parse($candidate, 18);
        $m = DecimalMath::parse($median, 18);
        $scale = max($a['scale'], $m['scale']);
        $ai = DecimalMath::rescaleInteger($a['digits'], $a['scale'], $scale);
        $mi = DecimalMath::rescaleInteger($m['digits'], $m['scale'], $scale);
        $diff = DecimalMath::absoluteDifference($ai, $mi);

        $left = DecimalInteger::multiplySmall($diff, 10000);
        $right = DecimalInteger::multiplySmall($mi, $maxDeviationBps);
        return DecimalInteger::compare($left, $right) <= 0;
    }
}
