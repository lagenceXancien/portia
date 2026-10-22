<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use Closure;
use WorkFolder\Domain\Entities\WorkFolderEntity;

/**
 * Builds a validated tree in a workspace, parents first: every folder is
 * found or created, then bound to its SharePoint folder. The run can be
 * replayed: a second run finds everything and creates nothing. Each
 * decision is given to the log as it is taken.
 */
final class WorkFolderTreeImporter
{
    public function __construct(
        private TreeFolderResolver $folders,
        private TreeBindingPlanner $bindings,
    ) {
    }

    /** @param Closure(string): void $log */
    public function run(TreeImportContext $context, TreeImportMode $mode, Closure $log): TreeImportReport
    {
        $report = new TreeImportReport();
        $log(sprintf(
            '%s: %s, %d folder(s), %s',
            $mode->value,
            $context->gateway->describe(),
            $context->tree->count(),
            $context->workspace->getName()->value,
        ));
        $visit = new TreeVisit($context->workspace, $context->operator, $context->gateway, $mode, $report, $log);
        foreach ($context->tree->folders as $node) {
            $this->visit($node, null, '', $visit);
        }

        return $report;
    }

    private function visit(TreeNode $node, ?WorkFolderEntity $parent, string $parentLabel, TreeVisit $visit): void
    {
        $label = $parentLabel === '' ? $node->name : $parentLabel . ' / ' . $node->name;
        // A parent that does not exist yet: nothing below it can exist either.
        [$folder, $status, $detail] = $parent === null && $parentLabel !== ''
            ? [null, TreeImportLine::FOLDER_TO_CREATE, '']
            : $this->folders->resolve($node, $parent, $visit->workspace, $visit->operator, $visit->mode);
        if ($status === TreeImportLine::FOLDER_ERROR) {
            $visit->record(new TreeImportLine(
                $label,
                $node->sharePointPath,
                $status,
                TreeImportLine::BINDING_NONE,
                $detail,
            ));

            return;
        }
        [$binding, $bindingDetail] = $this->bindings->plan($node, $folder, $visit->gateway, $visit->mode);
        $visit->record(new TreeImportLine(
            $label,
            $node->sharePointPath,
            $status,
            $binding,
            trim($detail . ' ' . $bindingDetail),
        ));

        foreach ($node->children as $child) {
            $this->visit($child, $folder, $label, $visit);
        }
    }
}
