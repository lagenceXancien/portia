<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\WebResearch;

final class NativeDnsResolver implements DnsResolverInterface
{
    public function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }

        $ips = [];
        $records = dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                $ip = $record['ip'] ?? $record['ipv6'] ?? null;
                if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP)) {
                    $ips[$ip] = $ip;
                }
            }
        }

        if ($ips === []) {
            foreach (gethostbynamel($host) ?: [] as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP)) {
                    $ips[$ip] = $ip;
                }
            }
        }

        return array_values($ips);
    }
}
