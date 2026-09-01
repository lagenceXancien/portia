<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\WebResearch;

final class WebResearchUrlGuard
{
    private const BLOCKED_IPV4_CIDRS = [
        '0.0.0.0/8',
        '10.0.0.0/8',
        '100.64.0.0/10',
        '127.0.0.0/8',
        '169.254.0.0/16',
        '172.16.0.0/12',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '192.31.196.0/24',
        '192.52.193.0/24',
        '192.88.99.0/24',
        '192.168.0.0/16',
        '192.175.48.0/24',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
    ];

    private const BLOCKED_IPV6_GLOBAL_CIDRS = [
        '2001::/32',       // Teredo.
        '2001:2::/48',     // Benchmarking.
        '2001:10::/28',    // ORCHIDv1.
        '2001:20::/28',    // ORCHIDv2.
        '2001:db8::/32',   // Documentation.
        '2002::/16',       // 6to4 embeds an IPv4 destination.
    ];

    private DnsResolverInterface $resolver;

    public function __construct(?DnsResolverInterface $resolver = null)
    {
        $this->resolver = $resolver ?? new NativeDnsResolver();
    }

    public function assertPublicHttpUrl(string $url): string
    {
        return $this->validate($url)->url;
    }

    public function validate(string $url): ValidatedPublicUrl
    {
        $url = trim($url);
        if ($url === '') {
            throw new WebResearchRequestException('Missing URL.');
        }

        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new WebResearchRequestException('Invalid URL.');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new WebResearchRequestException('Only HTTP and HTTPS URLs are allowed.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new WebResearchRequestException('URL credentials are not allowed.');
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        if ($port !== null && !in_array($port, [80, 443], true)) {
            throw new WebResearchRequestException('Only ports 80 and 443 are allowed.');
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), " \t\n\r\0\x0B[]"));
        if ($host === '') {
            throw new WebResearchRequestException('URL host is required.');
        }

        if (function_exists('idn_to_ascii') && !filter_var($host, FILTER_VALIDATE_IP)) {
            $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if (is_string($ascii) && $ascii !== '') {
                $host = strtolower($ascii);
            }
        }

        if ($this->isBlockedHostname($host) || $this->isBlockedIp($host)) {
            throw new WebResearchRequestException('This URL is not allowed for web reading.');
        }

        $addresses = $this->resolver->resolve($host);
        if ($addresses === []) {
            throw new WebResearchRequestException('URL host could not be resolved.');
        }

        foreach ($addresses as $address) {
            if ($this->isBlockedIp($address)) {
                throw new WebResearchRequestException('This URL resolves to a non-public address.');
            }
        }

        $normalizedHost = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)
            ? '[' . $host . ']'
            : $host;
        $normalizedUrl = $scheme . '://' . $normalizedHost;
        if ($port !== null) {
            $normalizedUrl .= ':' . $port;
        }
        $normalizedUrl .= (string) ($parts['path'] ?? '');
        if (isset($parts['query'])) {
            $normalizedUrl .= '?' . $parts['query'];
        }

        return new ValidatedPublicUrl($normalizedUrl, $host, $addresses);
    }

    private function isBlockedHostname(string $host): bool
    {
        if (
            $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
            || str_ends_with($host, '.home')
            || str_ends_with($host, '.lan')
        ) {
            return true;
        }

        return in_array($host, [
            'metadata.google.internal',
            '169.254.169.254.nip.io',
        ], true);
    }

    private function isBlockedIp(string $host): bool
    {
        if (!filter_var($host, FILTER_VALIDATE_IP)) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            foreach (self::BLOCKED_IPV4_CIDRS as $cidr) {
                if ($this->isInCidr($host, $cidr)) {
                    return true;
                }
            }

            return false;
        }

        // Only ordinary IPv6 global unicast is eligible. This excludes
        // mapped/compatible IPv4, NAT64, ULA, link-local, site-local and
        // multicast forms before considering special transition ranges.
        if (!$this->isInCidr($host, '2000::/3')) {
            return true;
        }

        foreach (self::BLOCKED_IPV6_GLOBAL_CIDRS as $cidr) {
            if ($this->isInCidr($host, $cidr)) {
                return true;
            }
        }

        return false;
    }

    private function isInCidr(string $address, string $cidr): bool
    {
        [$network, $prefixText] = explode('/', $cidr, 2);
        $packedIp = inet_pton($address);
        $packedNetwork = inet_pton($network);
        if (
            !is_string($packedIp)
            || !is_string($packedNetwork)
            || strlen($packedIp) !== strlen($packedNetwork)
        ) {
            return false;
        }

        $prefix = (int) $prefixText;
        $maximum = strlen($packedIp) * 8;
        if ($prefix < 0 || $prefix > $maximum) {
            return false;
        }

        $wholeBytes = intdiv($prefix, 8);
        if (
            $wholeBytes > 0
            && substr($packedIp, 0, $wholeBytes)
                !== substr($packedNetwork, 0, $wholeBytes)
        ) {
            return false;
        }

        $remainingBits = $prefix % 8;
        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;
        return (ord($packedIp[$wholeBytes]) & $mask)
            === (ord($packedNetwork[$wholeBytes]) & $mask);
    }
}
