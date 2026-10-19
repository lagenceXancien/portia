<?php

declare(strict_types=1);

namespace Microsoft\Application\SharePoint;

use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;

interface SharePointBrowserInterface
{
    /** @return list<SharePointDrive> */
    public function drives(GraphSecurityContext $context, string $siteId): array;
    public function root(GraphSecurityContext $context, SharePointDriveSelectionEntity $drive): SharePointItem;
    public function children(
        GraphSecurityContext $context,
        SharePointDriveSelectionEntity $drive,
        ?string $parentItemId,
        ?string $continuation,
        int $limit = 50,
        ?string $boundaryRootItemId = null,
    ): SharePointPage;
    public function item(GraphSecurityContext $context, SharePointDriveSelectionEntity $drive, string $itemId): SharePointItem;
    public function itemWithinRoot(
        GraphSecurityContext $context,
        SharePointDriveSelectionEntity $drive,
        string $itemId,
        string $rootItemId,
    ): SharePointItem;
    /** @return list<SharePointItem> */
    public function breadcrumbs(
        GraphSecurityContext $context,
        SharePointDriveSelectionEntity $drive,
        string $itemId,
        ?string $boundaryRootItemId = null,
    ): array;
}
