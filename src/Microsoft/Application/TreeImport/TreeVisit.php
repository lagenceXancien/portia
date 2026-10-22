<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use Closure;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** What one run of the importer carries down the tree: where, who, how, and where the lines go. */
final class TreeVisit
{
    /** @param Closure(string): void $log */
    public function __construct(
        public readonly WorkspaceEntity $workspace,
        public readonly UserEntity $operator,
        public readonly SharePointTreeGatewayInterface $gateway,
        public readonly TreeImportMode $mode,
        public readonly TreeImportReport $report,
        private Closure $log,
    ) {
    }

    public function record(TreeImportLine $line): void
    {
        $this->report->add($line);
        ($this->log)(sprintf(
            '%s: folder %s, binding %s%s',
            $line->label,
            $line->folder,
            $line->binding,
            $line->detail !== '' ? ' (' . $line->detail . ')' : '',
        ));
    }
}
