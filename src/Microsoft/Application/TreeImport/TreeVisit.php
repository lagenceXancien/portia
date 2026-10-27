<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** What one run carries down the tree: where, who, how, and where the lines go. */
final class TreeVisit
{
    public function __construct(
        public readonly WorkspaceEntity $workspace,
        public readonly UserEntity $operator,
        public readonly SharePointTreeGatewayInterface $gateway,
        public readonly TreeImportMode $mode,
        public readonly TreeImportReport $report,
    ) {
    }
}
