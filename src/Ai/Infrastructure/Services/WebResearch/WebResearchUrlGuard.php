<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\WebResearch;

use Shared\Infrastructure\Http\AddressGuard;

/**
 * Checks a URL a user gave before web reading, Veille or a source fetches it.
 * Which hosts and addresses are public is AddressGuard's decision, the one
 * rule set for user-supplied addresses (k10); this adds the URL shape, the
 * 80/443 port rule and an injectable resolver.
 */
final class WebResearchUrlGuard
{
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
        return AddressGuard::isReservedHost($host);
    }

    private function isBlockedIp(string $host): bool
    {
        return filter_var($host, FILTER_VALIDATE_IP) !== false
            && !AddressGuard::isPublicAddress($host);
    }
}
