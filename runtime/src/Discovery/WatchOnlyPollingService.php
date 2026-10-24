<?php
namespace CryptoPaymentRuntime\Discovery;

use CryptoPaymentCore\Chain\IncomingTransferScan;
use CryptoPaymentCore\Contracts\IncomingTransferDiscovery;
use CryptoPaymentCore\Tron\AddressCodec;
use CryptoPaymentCore\Tron\TronNetworkConfig;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Cron-safe, single-iteration watch-only polling orchestration.
 * All history API requests happen outside SQLite transactions.
 * It does NOT call Core submit, claim a transaction, or mutate a payment.
 */
final class WatchOnlyPollingService {
    private const WINDOW_MS = 3600000; // Each API query is a 1-hour UTC slice.
    private const OVERLAP_MS = 300000;  // Revisit 5 minutes when opening next slice.
    private const SETTLE_DELAY_MS = 120000; // Do not scan right up to wall-clock now.

    public function __construct(
        private readonly SqliteWatchStore $store,
        private readonly SqliteIncomingTransferCorrelator $correlator,
        private readonly IncomingTransferDiscovery $source,
        private readonly TronNetworkConfig $config
    ) {}

    /** @return array{targets:int,pages:int,observed:int,duplicates:int,ambiguous:int,errors:int,skipped:int} */
    public function run(DateTimeImmutable $now, int $maxTargets = 10, int $maxPagesPerTarget = 3): array {
        if ($maxTargets < 1 || $maxTargets > 100 || $maxPagesPerTarget < 1 || $maxPagesPerTarget > 20) {
            throw new \InvalidArgumentException('Watch limits must be within 1..100 targets and 1..20 pages per target.');
        }
        $safeEnd = $now->setTimezone(new DateTimeZone('UTC'))->getTimestamp() * 1000 - self::SETTLE_DELAY_MS;
        if ($safeEnd <= 0)throw new \InvalidArgumentException('Invalid watcher clock.');

        $items = array();
        foreach ($this->store->assignedMainnetTargets() as $row) {
            $receiver=AddressCodec::normalizeToHex((string)$row['address']);
            if ($receiver==='') {
                throw new \RuntimeException('Assigned inventory contains an invalid receiver address.');
            }
            $identity = array(
                'chain_code'=>'TRON','token_code'=>'USDT','network_code'=>'mainnet',
                'receiver_hex'=>$receiver,'contract_hex'=>$this->config->tokenContractHex,
                'provider_base'=>$this->config->apiBase
            );
            // Scope binds address, chain identity, contract and API origin. A
            // change never continues with a fingerprint from the old scope.
            $scope = hash('sha256',json_encode($identity, JSON_THROW_ON_ERROR));
            $state=$this->store->load($scope);
            $items[]=array('row'=>$row,'identity'=>$identity,'scope'=>$scope,
                'checkpoint'=>$state,
                'priority'=>$state===null?'0000':(string)$state['updated_at']);
        }
        // Fairness: prioritize never-watched or least-recently-visited wallets.
        usort($items,static fn(array $a,array $b):int =>
            strcmp($a['priority'],$b['priority']) ?: strcmp($a['scope'],$b['scope']));

        $stats=array('targets'=>0,'pages'=>0,'observed'=>0,'duplicates'=>0,'ambiguous'=>0,'errors'=>0,'skipped'=>0);
        foreach (array_slice($items,0,$maxTargets) as $item) {
            $stats['targets']++;
            $state=$item['checkpoint'];
            try {
                $row=$item['row'];
                $assignment=(string)($row['assigned_at']??'');
                $created=(string)($row['created_at']??'');
                if ($assignment===''||$created==='') {
                    throw new \RuntimeException('Assigned wallet/invoice timestamps are missing.');
                }
                $assignedAt=new DateTimeImmutable($assignment,new DateTimeZone('UTC'));
                $createdAt=new DateTimeImmutable($created,new DateTimeZone('UTC'));
                $firstMs=min($assignedAt->getTimestamp(),$createdAt->getTimestamp())*1000;
                if ($firstMs<=0)throw new \RuntimeException('Invalid first watch timestamp.');

                for ($pageIndex=0;$pageIndex<$maxPagesPerTarget;$pageIndex++) {
                    if ($state!==null && $state['next_cursor']!==null) {
                        $since=(int)$state['window_start_ms'];
                        $until=(int)$state['window_end_ms'];
                        $cursor=(string)$state['next_cursor'];
                    } else {
                        $done=$state===null||$state['completed_until_ms']===null
                            ? null:(int)$state['completed_until_ms'];
                        if ($done!==null && $done>=$safeEnd) {
                            $stats['skipped']++;
                            break;
                        }
                        $since=$done===null?$firstMs:max($firstMs,$done-self::OVERLAP_MS);
                        $until=min($safeEnd,$since+self::WINDOW_MS);
                        $cursor=null;
                        if ($until<=$since || ($done!==null && $until<=$done)) {
                            $stats['skipped']++;
                            break;
                        }
                    }
                    $query=new IncomingTransferScan(
                        'TRON','USDT',$item['identity']['receiver_hex'],$since,$until,100,$cursor
                    );
                    // Never hold a DB transaction or settlement lock over GET.
                    $page=$this->source->scan($query);
                    $decisions=$this->correlator->correlatePage($page->candidates);
                    $result=$this->store->commitPage(
                        $item['scope'],$item['identity'],$state,$query,$page,$decisions,$now
                    );
                    $stats['pages']++;
                    $stats['observed']+=$result['new'];
                    $stats['duplicates']+=$result['duplicates'];
                    $stats['ambiguous']+=$result['ambiguous'];
                    $state=$this->store->load($item['scope']);
                    if ($state===null)throw new \RuntimeException('Committed watch cursor is unavailable.');
                }
            } catch (\Throwable $e) {
                // Do not advance a checkpoint on any provider, parsing, storage
                // or concurrency error. The next scheduled run safely retries.
                $stats['errors']++;
            }
        }
        return $stats;
    }
}
