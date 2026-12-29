<?php

declare(strict_types=1);

namespace KabarKampus\Support;

final class Ip
{
    public static function isValidCidr(string $cidr): bool
    {
        $parts = explode('/', $cidr);
        if (count($parts) !== 2 || !ctype_digit($parts[1])) {
            return false;
        }
        $bin = @inet_pton($parts[0]);
        if ($bin === false) {
            return false;
        }
        $max = strlen($bin) * 8;
        return (int) $parts[1] <= $max;
    }

    public static function inCidr(string $ip, string $cidr): bool
    {
        if (!self::isValidCidr($cidr)) {
            return false;
        }
        [$net, $bits] = explode('/', $cidr);
        $ipBin = @inet_pton($ip);
        $netBin = @inet_pton($net);
        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }
        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);
        if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
            return false;
        }
        $rem = $bits % 8;
        if ($rem === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rem)) & 0xFF;
        return (ord($ipBin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask);
    }

    /** @param list<string> $cidrs */
    public static function inAny(string $ip, array $cidrs): bool
    {
        foreach ($cidrs as $cidr) {
            if (self::inCidr($ip, $cidr)) {
                return true;
            }
        }
        return false;
    }
}
