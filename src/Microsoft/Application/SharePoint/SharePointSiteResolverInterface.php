<?php

declare(strict_types=1);

namespace Microsoft\Application\SharePoint;

use Microsoft\Application\Graph\GraphSecurityContext;

interface SharePointSiteResolverInterface
{
    public function byUrl(GraphSecurityContext $context, string $url): SharePointSiteCandidate;
    public function byId(GraphSecurityContext $context, string $siteId): SharePointSiteCandidate;
}
