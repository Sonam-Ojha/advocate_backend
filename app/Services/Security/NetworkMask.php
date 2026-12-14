<?php

namespace App\Services\Security;

/**
 * Masks an IP address to its network (Phase 19, D3, D4): IPv4 to /24 ("203.0.113.0/24"), IPv6 to /48. The full address is
 * never stored by the sessions or alerts tables, and no location is looked up (that would be an outside service).
 */
class NetworkMask
{
    public static function mask(?string $ip): ?string
    {
        $ip = trim((string) $ip);
        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return null;
        }
        if (strlen($packed) === 4) {
            return inet_ntop(substr($packed, 0, 3)."\0").'/24';
        }
        // An IPv4-mapped IPv6 address (::ffff:a.b.c.d) is masked as IPv4.
        if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return inet_ntop(substr($packed, 12, 3)."\0").'/24';
        }

        return inet_ntop(substr($packed, 0, 6).str_repeat("\0", 10)).'/48';
    }
}
