<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderPlacement;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/**
 * Builds the chosen tree in a workspace, parents first: every folder is
 * found or created, then bound to its SharePoint folder. The run can be
 * replayed: a second run finds everything and creates nothing, and the
 * folders SharePoint gained since show up as folders to create.
 */
final class WorkFolderTreeImporter
{
    public function __construct(
        private TreeFolderResolver $folders,
        private TreeBindingPlanner $bindings,
        private WorkFolderPlacement $placement = new WorkFolderPlacement(),
    ) {
    }

    public function run(TreeImportContext $context, TreeImportMode $mode): TreeImportReport
    {
        $report = new TreeImportReport();
        $visit = new TreeVisit($context->workspace, $context->operator, $context->gateway, $mode, $report);
        foreach ($context->tree->folders as $node) {
            $this->visit($node, null, null, '', $visit);
        }

        return $report;
    }

    private function visit(
        TreeNode $node,
        ?TreeNode $parentNode,
        ?WorkFolderEntity $parent,
        string $parentLabel,
        TreeVisit $visit,
    ): void {
        $label = $parentLabel === '' ? $node->name : $parentLabel . ' / ' . $node->name;
        [$folder, $status, $detail] = $this->resolve($node, $parentNode, $parent, $parentLabel, $visit);
        if ($status === TreeImportLine::FOLDER_ERROR) {
            $visit->report->add(new TreeImportLine(
                $label,
                $node->sharePointPath,
                $node->type->value,
                $status,
                TreeImportLine::BINDING_NONE,
                $detail,
            ));

            return;
        }
        [$binding, $bindingDetail] = $this->bindings->plan($node, $folder, $visit->gateway, $visit->mode);
        $visit->report->add(new TreeImportLine(
            $label,
            $node->sharePointPath,
            $node->type->value,
            $status,
            $binding,
            trim($detail . ' ' . $bindingDetail),
        ));
        foreach ($node->children as $child) {
            $this->visit($child, $node, $folder, $label, $visit);
        }
    }

    /** @return array{0: ?WorkFolderEntity, 1: string, 2: string} */
    private function resolve(
        TreeNode $node,
        ?TreeNode $parentNode,
        ?WorkFolderEntity $parent,
        string $parentLabel,
        TreeVisit $visit,
    ): array {
        // The rule by level may put a team below a client: refused before anything is looked up.
        if (!$this->placement->allows($node->type, $parentNode?->type)) {
            return [null, TreeImportLine::FOLDER_ERROR, $node->type === WorkFolderType::TEAM
                ? 'a team stays at the top of the workspace'
                : 'a client sits at the top of the workspace or in a team'];
        }
        // A parent that does not exist yet: nothing below it can exist either.
        if ($parent === null && $parentLabel !== '') {
            return [null, TreeImportLine::FOLDER_TO_CREATE, ''];
        }

        return $this->folders->resolve($node, $parent, $visit->workspace, $visit->operator, $visit->mode);
    }
}
