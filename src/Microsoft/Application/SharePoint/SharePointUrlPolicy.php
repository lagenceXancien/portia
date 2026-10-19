<?php

declare(strict_types=1);

namespace Microsoft\Application\SharePoint;

use DomainException;

final class SharePointUrlPolicy
{
    public function canonicalize(string $url): string
    {
        $parts = parse_url(trim($url));
        $host = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));
        if (
            $parts === false
            || ($parts['scheme'] ?? null) !== 'https'
            || !preg_match('/^[a-z0-9-]+\.sharepoint\.com$/', $host)
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['port'])
            || isset($parts['fragment'])
        ) {
            throw new DomainException('Untrusted SharePoint URL.');
        }
        $path = (string) ($parts['path'] ?? '/');
        if (str_contains(rawurldecode($path), '..') || strlen($path) > 2048) {
            throw new DomainException('Untrusted SharePoint URL.');
        }

        return 'https://' . $host . '/' . ltrim($path, '/');
    }

    public function hostname(string $canonicalUrl): string
    {
        $this->canonicalize($canonicalUrl);
        return (string) parse_url($canonicalUrl, PHP_URL_HOST);
    }
}
