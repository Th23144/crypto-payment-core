<?php
namespace CryptoPaymentCore\Bitcoin;

use CryptoPaymentCore\Support\Base58;

final class AddressCodec {
    private const BECH32 = 1;
    private const BECH32M = 0x2bc830a3;
    private const CHARSET = 'qpzry9x8gf2tvdw0s3jn54khce6mua7l';

    public static function normalize(string $address, string $network): string {
        $address = trim($address);
        if ($address === '') return '';

        $network = strtolower(trim($network));
        $base58Versions = match ($network) {
            'main', 'mainnet' => array(0x00,0x05),
            'test', 'testnet', 'signet', 'regtest' => array(0x6f,0xc4),
            default => array(),
        };
        $hrp = match ($network) {
            'main', 'mainnet' => 'bc',
            'test', 'testnet', 'signet' => 'tb',
            'regtest' => 'bcrt',
            default => '',
        };
        if (!$base58Versions || $hrp === '') return '';

        $decoded = Base58::decode($address);
        if ($decoded !== false && strlen($decoded) === 25) {
            $payload = substr($decoded, 0, 21);
            $checksum = substr($decoded, 21, 4);
            $hash = hash('sha256', hash('sha256', $payload, true), true);
            if (hash_equals(substr($hash, 0, 4), $checksum)
                && in_array(ord($payload[0]), $base58Versions, true)) {
                return $address;
            }
        }

        $segwit = self::decodeSegwit($address);
        if ($segwit === null || $segwit['hrp'] !== $hrp) {
            return '';
        }
        return strtolower($address);
    }

    private static function decodeSegwit(string $address): ?array {
        if (strtolower($address) !== $address && strtoupper($address) !== $address) {
            return null;
        }
        $address = strtolower($address);
        $pos = strrpos($address, '1');
        if ($pos === false || $pos < 1 || $pos + 7 > strlen($address)) {
            return null;
        }

        $hrp = substr($address, 0, $pos);
        $dataPart = substr($address, $pos + 1);
        $data = array();
        for ($i=0,$n=strlen($dataPart);$i<$n;$i++) {
            $v = strpos(self::CHARSET, $dataPart[$i]);
            if ($v === false) return null;
            $data[] = $v;
        }

        $polymod = self::polymod(array_merge(self::hrpExpand($hrp), $data));
        $encoding = $polymod === self::BECH32 ? self::BECH32 : ($polymod === self::BECH32M ? self::BECH32M : 0);
        if ($encoding === 0) return null;

        $payload = array_slice($data, 0, -6);
        if (!$payload) return null;
        $version = array_shift($payload);
        if ($version < 0 || $version > 16) return null;

        $program = self::convertBits($payload, 5, 8, false);
        if ($program === null || count($program) < 2 || count($program) > 40) return null;
        if ($version === 0) {
            if ($encoding !== self::BECH32 || !in_array(count($program), array(20,32), true)) return null;
        } elseif ($encoding !== self::BECH32M) {
            return null;
        }

        return array('hrp'=>$hrp,'version'=>$version,'program'=>$program);
    }

    private static function hrpExpand(string $hrp): array {
        $out = array();
        for ($i=0,$n=strlen($hrp);$i<$n;$i++) $out[] = ord($hrp[$i]) >> 5;
        $out[] = 0;
        for ($i=0,$n=strlen($hrp);$i<$n;$i++) $out[] = ord($hrp[$i]) & 31;
        return $out;
    }

    private static function polymod(array $values): int {
        $chk = 1;
        $gen = array(0x3b6a57b2,0x26508e6d,0x1ea119fa,0x3d4233dd,0x2a1462b3);
        foreach ($values as $v) {
            $top = $chk >> 25;
            $chk = (($chk & 0x1ffffff) << 5) ^ $v;
            for ($i=0;$i<5;$i++) if (($top >> $i) & 1) $chk ^= $gen[$i];
        }
        return $chk;
    }

    private static function convertBits(array $data, int $fromBits, int $toBits, bool $pad): ?array {
        $acc=0;$bits=0;$ret=array();$maxv=(1<<$toBits)-1;$maxAcc=(1<<($fromBits+$toBits-1))-1;
        foreach($data as $value){
            if($value<0 || ($value>>$fromBits)!==0) return null;
            $acc=(($acc<<$fromBits)|$value)&$maxAcc;
            $bits+=$fromBits;
            while($bits>=$toBits){$bits-=$toBits;$ret[]=($acc>>$bits)&$maxv;}
        }
        if($pad){
            if($bits)$ret[]=($acc<<($toBits-$bits))&$maxv;
        } elseif($bits>=$fromBits || (($acc<<($toBits-$bits))&$maxv)!==0) {
            return null;
        }
        return $ret;
    }
}
