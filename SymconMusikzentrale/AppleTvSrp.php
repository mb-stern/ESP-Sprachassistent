<?php
declare(strict_types=1);

namespace SymconMusic;

use RuntimeException;

final class AppleTvSrp
{
    // The RFC 5054 3072-bit group used by HomeKit Pair Setup.
    private const PRIME = <<<'HEX'
FFFFFFFFFFFFFFFFC90FDAA22168C234C4C6628B80DC1CD129024E088A67CC74
020BBEA63B139B22514A08798E3404DDEF9519B3CD3A431B302B0A6DF25F1437
4FE1356D6D51C245E485B576625E7EC6F44C42E9A637ED6B0BFF5CB6F406B7ED
EE386BFB5A899FA5AE9F24117C4B1FE649286651ECE45B3DC2007CB8A163BF05
98DA48361C55D39A69163FA8FD24CF5F83655D23DCA3AD961C62F356208552BB
9ED529077096966D670C354E4ABC9804F1746C08CA18217C32905E462E36CE3B
E39E772C180E86039B2783A2EC07A28FB5C55DF06F4C52C9DE2BCBF695581718
3995497CEA956AE515D2261898FA051015728E5A8AAAC42DAD33170D04507A33
A85521ABDF1CBA64ECFB850458DBEF0A8AEA71575D060C7DB3970F85A6E1E4C7
ABF5AE8CDB0933D71E8C94E04A25619DCEE3D2261AD2EE6BF12FFA06D98A0864
D87602733EC86A64521F2B18177B200CBBE117577A615D6C770988C0BAD946E2
08E24FA074E5AB3143DB5BFCE0FD108E4B82D120A93AD2CAFFFFFFFFFFFFFFFF
HEX;

    public static function client(string $salt, string $server, #[\SensitiveParameter] string $pin,
                                  #[\SensitiveParameter] string $private): array
    {
        if (!function_exists('bcpowmod')) throw new RuntimeException('Die PIN-Kopplung benötigt BCMath in Symcon.');
        if (strlen($salt) !== 16 || strlen($server) < 1 || strlen($server) > 384) {
            throw new RuntimeException('Ungültige Daten für die Apple-TV-PIN-Kopplung.');
        }
        $prime = hex2bin(str_replace("\n", '', self::PRIME));
        $modulus = self::decimal($prime);
        $b = self::decimal($server);
        if (bcmod($b, $modulus, 0) === '0') throw new RuntimeException('Ungültiger SRP-Schlüssel vom Apple TV.');
        $a = self::decimal($private);
        $public = self::bytes(bcpowmod('5', $a, $modulus, 0));
        $k = self::decimal(self::digest($prime . str_pad("\x05", 384, "\0", STR_PAD_LEFT)));
        $u = self::decimal(self::digest(str_pad($public, 384, "\0", STR_PAD_LEFT) .
            str_pad($server, 384, "\0", STR_PAD_LEFT)));
        if ($u === '0') throw new RuntimeException('Apple TV meldet ungültige SRP-Parameter.');
        $x = self::decimal(self::digest($salt . self::digest('Pair-Setup:' . $pin)));
        $base = bcmod(bcsub($b, bcmul($k, bcpowmod('5', $x, $modulus, 0), 0), 0), $modulus, 0);
        if ($base[0] === '-') $base = bcadd($base, $modulus, 0);
        $exponent = bcadd($a, bcmul($u, $x, 0), 0);
        $session = self::digest(self::bytes(bcpowmod($base, $exponent, $modulus, 0)));
        $proof = self::digest((self::digest($prime) ^ self::digest("\x05")) .
            self::digest('Pair-Setup') . $salt . $public . ltrim($server, "\0") . $session);
        return [$public, $proof, self::digest($public . $proof . $session), $session];
    }

    private static function digest(string $bytes): string
    {
        return hash('sha512', $bytes, true);
    }

    private static function decimal(string $bytes): string
    {
        $value = '0';
        foreach (unpack('C*', $bytes) as $byte) $value = bcadd(bcmul($value, '256', 0), (string) $byte, 0);
        return $value;
    }

    private static function bytes(string $value): string
    {
        $bytes = '';
        while ($value !== '0') {
            $bytes .= chr((int) bcmod($value, '256', 0));
            $value = bcdiv($value, '256', 0);
        }
        return strrev($bytes);
    }
}
