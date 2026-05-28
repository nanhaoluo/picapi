<?php

namespace App\Services;

class RemoteUrlGuard
{
    public static function validate(string $url, ?string &$resolvedIp = null): bool
    {
        $resolvedIp = null;

        $parts = parse_url($url);
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }

        $scheme = strtolower((string) $parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        $host = trim((string) $parts['host'], '[]');
        if ($host === '' || preg_match('/[\x00-\x20]/', $host) === 1) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (!self::isPublicIp($host)) {
                return false;
            }

            $resolvedIp = $host;
            return true;
        }

        $ips = self::resolveHost($host);
        if ($ips === []) {
            return false;
        }

        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                return false;
            }
        }

        $resolvedIp = $ips[0];
        return true;
    }

    public static function isPublicIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /**
     * @return list<string>
     */
    private static function resolveHost(string $host): array
    {
        $ips = [];

        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_A + DNS_AAAA) ?: [];
            foreach ($records as $record) {
                $ip = $record['ip'] ?? $record['ipv6'] ?? null;
                if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP)) {
                    $ips[] = $ip;
                }
            }
        }

        if ($ips === []) {
            $ipv4 = @gethostbyname($host);
            if (is_string($ipv4) && $ipv4 !== $host && filter_var($ipv4, FILTER_VALIDATE_IP)) {
                $ips[] = $ipv4;
            }
        }

        return array_values(array_unique($ips));
    }
}
