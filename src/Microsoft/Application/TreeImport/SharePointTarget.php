<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\Entities\SharePointSiteConnectionEntity;

/** The connected site and library a tree maps, and the delegated context of the operator. */
final class SharePointTarget
{
    public function __construct(
        public readonly SharePointSiteConnectionEntity $site,
        public readonly SharePointDriveSelectionEntity $drive,
        public readonly GraphSecurityContext $context,
    ) {
    }
}
