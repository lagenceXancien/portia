<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use Throwable;
use User\Domain\Entities\UserEntity;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The folder of the workspace a node of the tree stands for: found by its
 * parent and its name without case, among the folders that are not in the
 * trash, or created when the run writes. Nothing is ever renamed, retyped
 * or deleted: a folder that exists is reused as it is.
 */
final class TreeFolderResolver
{
    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderService $service,
    ) {
    }

    /**
     * The folder, its status for the line, and a detail. The folder is null
     * in a dry run when it does not exist yet.
     *
     * @return array{0: ?WorkFolderEntity, 1: string, 2: string}
     */
    public function resolve(
        TreeNode $node,
        ?WorkFolderEntity $parent,
        WorkspaceEntity $workspace,
        UserEntity $operator,
        TreeImportMode $mode,
    ): array {
        $existing = $this->find($workspace, $parent, $node->name);
        if ($existing !== null) {
            return $existing->getType() === $node->type
                ? [$existing, TreeImportLine::FOLDER_EXISTS, '']
                : [null, TreeImportLine::FOLDER_ERROR, sprintf(
                    'exists as a %s, the tree wants a %s; nothing is changed',
                    $existing->getType()->value,
                    $node->type->value,
                )];
        }
        if ($mode === TreeImportMode::DRY_RUN) {
            return [null, TreeImportLine::FOLDER_TO_CREATE, ''];
        }
        try {
            $created = $this->service->create($workspace, $node->type, $node->name, $operator, parent: $parent);
        } catch (Throwable $exception) {
            return [null, TreeImportLine::FOLDER_ERROR, $exception->getMessage()];
        }

        return [$created, TreeImportLine::FOLDER_CREATED, ''];
    }

    public function find(WorkspaceEntity $workspace, ?WorkFolderEntity $parent, string $name): ?WorkFolderEntity
    {
        $query = $this->folders->filterByWorkspace($workspace)->filterNotTrashed();
        $query = $parent === null ? $query->filterRoot() : $query->filterByParent($parent);
        $wanted = mb_strtolower(trim($name));
        foreach ($query as $folder) {
            if ($folder instanceof WorkFolderEntity && mb_strtolower(trim($folder->getName())) === $wanted) {
                return $folder;
            }
        }

        return null;
    }
}
