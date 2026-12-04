<?php

declare(strict_types=1);

namespace Wohnpilot\Auth;

/**
 * The address failed attempts are counted by. An IPv6 connection usually
 * owns a whole /64 and can pick any address in it, so its attempts count
 * for the /64 together; IPv4 counts per address.
 */
final class ClientAddress
{
    public static function of(string $ip): string
    {
        $packed = @inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16) {
            return $ip;
        }
        // IPv4 mapped into IPv6 (::ffff:192.0.2.1) is the IPv4 address
        if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            return (string) inet_ntop(substr($packed, 12));
        }
        return inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
    }
}
