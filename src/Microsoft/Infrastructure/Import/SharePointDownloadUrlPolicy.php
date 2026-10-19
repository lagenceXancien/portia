<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Import;

use DomainException;

final class SharePointDownloadUrlPolicy
{
    /** @var list<string> */
    private const MICROSOFT_DOWNLOAD_SUFFIXES = [
        '1drv.com',
        'onedrive.com',
        'sharepoint.com',
        'sharepoint-df.com',
        'sharepointonline.com',
    ];

    public function assertAllowed(string $url, string $siteHostname): void
    {
        $parts = parse_url($url);
        if ($parts === false || strlen($url) > 8192) {
            throw new DomainException('SharePoint download target is not allowed.');
        }

        $host = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));
        $siteHost = strtolower(rtrim($siteHostname, '.'));
        $validHost = hash_equals($siteHost, $host);
        foreach (self::MICROSOFT_DOWNLOAD_SUFFIXES as $suffix) {
            $validHost = $validHost || $host === $suffix || str_ends_with($host, '.' . $suffix);
        }

        if (
            ($parts['scheme'] ?? null) !== 'https'
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['port'])
            || ($parts['path'] ?? '') === ''
            || !$validHost
            || filter_var($host, FILTER_VALIDATE_IP) !== false
        ) {
            throw new DomainException('SharePoint download target is not allowed.');
        }
    }
}
