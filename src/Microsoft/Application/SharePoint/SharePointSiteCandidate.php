<?php

declare(strict_types=1);

namespace Microsoft\Application\SharePoint;

final readonly class SharePointSiteCandidate
{
    public function __construct(public string $siteId, public string $webUrl, public string $hostname)
    {
    }
}
