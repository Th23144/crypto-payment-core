<?php
namespace CryptoPaymentRuntime\ReceivingAddress;

use CryptoPaymentCore\Contracts\Clock;
use CryptoPaymentCore\Contracts\LockManager;

final class BitcoinDescriptorReplenisher implements ReceivingAddressReplenisher {
    public function __construct(
        private readonly ConfiguredBitcoinDescriptorSourceRegistry $sources,
        private readonly ReceivingAddressDerivationStore $states,
        private readonly ReceivingAddressStore $addresses,
        private readonly LockManager $locks,
        private readonly Clock $clock
    ) {}

    public function replenish(string $chainCode,string $assetCode,int $count):array {
        $chain=strtoupper(trim($chainCode));
        $asset=strtoupper(trim($assetCode));
        if($count<1||$count>100) {
            throw new ReceivingAddressDerivationException('invalid_count','Derivation count must be between 1 and 100.');
        }
        $source=$this->sources->find($chain,$asset);
        if($source===null) {
            throw new ReceivingAddressDerivationException(
                'source_unavailable',
                'No watch-only receiving descriptor is configured for this chain/asset.'
            );
        }

        // Network calls happen before the critical SQLite transaction. The
        // compare-and-swap cursor below detects concurrent derivation races and
        // retries from the new cursor without burning an address-index range.
        $prepared=$source->prepare();
        $network=$source->networkCode();

        for($attempt=0;$attempt<3;$attempt++) {
            $state=$this->states->state($chain,$asset,$network);
            if($state!==null&&$state['descriptor_fingerprint']!==$prepared['descriptor_fingerprint']) {
                throw new ReceivingAddressDerivationException(
                    'descriptor_changed',
                    'Configured receiving descriptor changed after derivation state was initialized.'
                );
            }
            $start=$state===null?0:(int)$state['next_index'];
            $derived=$source->derive($prepared,$start,$count);
            $now=$this->clock->now();

            $committed=$this->locks->synchronized(
                'receiving-derivation:'.$chain.':'.$asset.':'.$network,
                function() use($chain,$asset,$network,$prepared,$start,$count,$derived,$now) {
                    $current=$this->states->state($chain,$asset,$network);
                    if($current===null) {
                        $current=$this->states->initialize(
                            $chain,$asset,$network,$prepared['descriptor_fingerprint'],$now
                        );
                    }
                    if($current['descriptor_fingerprint']!==$prepared['descriptor_fingerprint']) {
                        throw new ReceivingAddressDerivationException(
                            'descriptor_changed',
                            'Configured receiving descriptor changed after derivation state was initialized.'
                        );
                    }
                    if((int)$current['next_index']!==$start)return null;

                    $entries=[];
                    foreach($derived as $offset=>$address) {
                        $entries[]=[
                            'address'=>$address,
                            'label'=>'watch-only index '.($start+$offset),
                        ];
                    }
                    $registered=$this->addresses->registerMany(
                        $chain,$asset,$network,$entries,$now
                    );
                    $next=$start+$count;
                    if(!$this->states->advance(
                        $chain,$asset,$network,$prepared['descriptor_fingerprint'],$start,$next,$now
                    )) {
                        throw new ReceivingAddressDerivationException(
                            'cursor_conflict',
                            'Receiving-address derivation cursor changed during commit.'
                        );
                    }
                    $counts=$this->addresses->counts($chain,$asset,$network);
                    return [
                        'chain'=>$chain,'asset'=>$asset,'network'=>$network,
                        'source_type'=>'bitcoin_core_descriptor',
                        'descriptor_fingerprint'=>$prepared['descriptor_fingerprint'],
                        'start_index'=>$start,'end_index'=>$next-1,'next_index'=>$next,
                        'requested'=>$count,'created'=>$registered['created'],'existing'=>$registered['existing'],
                        'inventory'=>$counts,'addresses'=>$registered['rows'],
                    ];
                }
            );
            if($committed!==null)return $committed;
        }

        throw new ReceivingAddressDerivationException(
            'derivation_busy',
            'Receiving-address derivation cursor changed repeatedly; retry the request.'
        );
    }

    public function status():array {
        $out=[];
        foreach($this->sources->all() as $source) {
            $state=$this->states->state(
                $source->chainCode(),$source->assetCode(),$source->networkCode()
            );
            $out[]=[
                'chain'=>$source->chainCode(),'asset'=>$source->assetCode(),'network'=>$source->networkCode(),
                'source_type'=>'bitcoin_core_descriptor',
                'initialized'=>$state!==null,
                'descriptor_fingerprint'=>$state['descriptor_fingerprint']??null,
                'next_index'=>$state===null?0:(int)$state['next_index'],
            ];
        }
        return $out;
    }
}
