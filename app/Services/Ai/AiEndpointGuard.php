<?php

namespace App\Services\Ai;

use App\Enums\AiProviderKey;

/**
 * SSRF check for an AI provider base URL a Super Admin sets (Phase 16, docs/AI_MANAGEMENT.md): http / https only, no
 * credentials in the URL, and no private, loopback, link-local, carrier-grade NAT, reserved or cloud metadata address —
 * neither as a literal IP nor (with `legalworkspace.platform.ai_endpoint_dns_check`) after resolving the host name. The one
 * exception is the local Ollama address configured in .env (OLLAMA_BASE_URL), for the Ollama provider only.
 *
 * `problem()` returns null when the URL is allowed, otherwise a code: scheme | credentials | invalid_host | private.
 */
class AiEndpointGuard
{
    /** Host names that always point inside the machine or the cloud account. */
    private const BLOCKED_HOSTS = ['localhost', 'metadata', 'metadata.google.internal', 'instance-data', 'instance-data.ec2.internal'];

    public function problem(AiProviderKey $key, string $url): ?string
    {
        $parts = parse_url(trim($url));
        if ($parts === false || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            return 'scheme';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'credentials';
        }
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '' || str_contains($host, '%')) {
            return 'invalid_host';
        }
        if ($key === AiProviderKey::Ollama && $this->isConfiguredOllama($parts)) {
            return null;
        }

        $host = rtrim($host, '.');
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $this->publicIp($host) ? null : 'private';
        }
        // Numeric forms the resolver would read as an address (2130706433, 0x7f.1, 017700000001).
        if (preg_match('/^[0-9.]+$/', $host) || preg_match('/^(0x[0-9a-f]+\.?)+$/', $host)) {
            return 'invalid_host';
        }
        if (in_array($host, self::BLOCKED_HOSTS, true) || str_ends_with($host, '.localhost') || str_ends_with($host, '.internal')
            || str_ends_with($host, '.local')) {
            return 'private';
        }
        if ((bool) config('legalworkspace.platform.ai_endpoint_dns_check', true)) {
            foreach ($this->resolve($host) as $ip) {
                if (! $this->publicIp($ip)) {
                    return 'private';
                }
            }
        }

        return null;
    }

    /** Public unicast only: no private, loopback, link-local (incl. 169.254.169.254), reserved, CGNAT or mapped addresses. */
    public function publicIp(string $ip): bool
    {
        // IPv4-mapped / -compatible IPv6 (::ffff:127.0.0.1) is judged as the IPv4 address.
        if (preg_match('/^::(ffff:)?(\d{1,3}(\.\d{1,3}){3})$/i', $ip, $m)) {
            $ip = $m[2];
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $long = ip2long($ip);
            $in = fn (string $net, int $bits) => ($long & (-1 << (32 - $bits)) & 0xFFFFFFFF) === (ip2long($net) & (-1 << (32 - $bits)) & 0xFFFFFFFF);

            return ! ($in('100.64.0.0', 10) || $in('169.254.0.0', 16) || $in('127.0.0.0', 8) || $in('0.0.0.0', 8)
                || $in('192.0.0.0', 24) || $in('198.18.0.0', 15) || $in('224.0.0.0', 4) || $in('240.0.0.0', 4));
        }
        $packed = inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        $first = ord($packed[0]);
        $second = ord($packed[1]);

        // Unique local fc00::/7, link-local fe80::/10, multicast ff00::/8, loopback / unspecified.
        return ! (($first & 0xFE) === 0xFC || ($first === 0xFE && ($second & 0xC0) === 0x80) || $first === 0xFF
            || $packed === inet_pton('::1') || $packed === inet_pton('::'));
    }

    /** @return list<string> */
    protected function resolve(string $host): array
    {
        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        foreach (is_array($records) ? $records : [] as $record) {
            if (isset($record['ip'])) {
                $ips[] = (string) $record['ip'];
            } elseif (isset($record['ipv6'])) {
                $ips[] = (string) $record['ipv6'];
            }
        }

        return $ips;
    }

    /** @param  array<string, mixed>  $parts */
    private function isConfiguredOllama(array $parts): bool
    {
        $configured = parse_url((string) config('legalworkspace.ai.providers.ollama.base_url', ''));
        if (! is_array($configured) || ! isset($configured['host'])) {
            return false;
        }
        $port = fn (array $p) => (int) ($p['port'] ?? (strtolower((string) ($p['scheme'] ?? 'http')) === 'https' ? 443 : 80));

        return strtolower(trim((string) $configured['host'], '[]')) === strtolower(trim((string) $parts['host'], '[]'))
            && strtolower((string) ($configured['scheme'] ?? '')) === strtolower((string) $parts['scheme'])
            && $port($configured) === $port($parts);
    }
}
