<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;

/** The followed library the tree comes from, and the delegated context of the operator on it. */
final class SharePointTarget
{
    public function __construct(
        public readonly SharePointDriveSelectionEntity $drive,
        public readonly GraphSecurityContext $context,
    ) {
    }
}
