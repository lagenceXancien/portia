<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\VisualStudio;

use Easy\Router\Attributes\Path;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Validation\ValidationException;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;
use VisualStudio\Domain\Exceptions\VisualStudioProjectNotFoundException;
use VisualStudio\Domain\Repositories\VisualStudioProjectRepositoryInterface;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Exceptions\WorkFolderNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Path('/visual-studio/projects')]
abstract class VisualStudioProjectsApi extends Api
{
    protected function findProject(
        VisualStudioProjectRepositoryInterface $projects,
        string $id,
        WorkspaceEntity $workspace,
        UserEntity $user
    ): VisualStudioProjectEntity {
        try {
            $project = $projects->ofId(new Id($id));
        } catch (VisualStudioProjectNotFoundException $th) {
            throw new NotFoundException(previous: $th);
        }

        if (
            !$project->getWorkspace()->getId()->equals($workspace->getId())
            || !$project->getUser()->getId()->equals($user->getId())
        ) {
            throw new NotFoundException();
        }

        return $project;
    }

    protected function normalizeArray(mixed $value): array
    {
        if (!is_array($value) && !is_object($value)) {
            return [];
        }

        return json_decode(json_encode($value), true) ?: [];
    }

    protected function normalizeProjectMetadata(
        mixed $value,
        WorkFolderRepositoryInterface $folders,
        WorkspaceEntity $workspace,
        UserEntity $user
    ): ?array {
        if (!$value) {
            return null;
        }

        $metadata = $this->normalizeArray($value);
        $folderId = trim((string) ($metadata['work_folder_id'] ?? ''));

        if ($folderId === '') {
            return $this->clearWorkFolderMetadata($metadata);
        }

        try {
            $folder = $folders->ofId(new Id($folderId));
        } catch (WorkFolderNotFoundException $th) {
            throw new ValidationException(
                'Selected work folder is not available.',
                'metadata.work_folder_id',
                previous: $th
            );
        }

        if (!$folder->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new ValidationException(
                'Selected work folder is not available.',
                'metadata.work_folder_id'
            );
        }

        (new WorkFolderAccessControl())->denyUnlessGranted(
            Permission::WORK_FOLDER_READ,
            $user,
            $workspace
        );

        return $this->mergeWorkFolderMetadata($metadata, $folder);
    }

    private function mergeWorkFolderMetadata(array $metadata, WorkFolderEntity $folder): array
    {
        $parent = $folder->getParent();
        $metadata = $this->clearWorkFolderMetadata($metadata);

        return [
            ...$metadata,
            'work_folder_href' => '/app/work-folders/' . (string) $folder->getId(),
            'work_folder_id' => (string) $folder->getId(),
            'work_folder_name' => $folder->getName(),
            'work_folder_parent_id' => $parent ? (string) $parent->getId() : '',
            'work_folder_parent_name' => $parent ? $parent->getName() : '',
            'work_folder_summary' => $folder->getSummary() ?: '',
            'work_folder_type' => $folder->getType()->value,
        ];
    }

    private function clearWorkFolderMetadata(array $metadata): array
    {
        foreach ([
            'work_folder_href',
            'work_folder_id',
            'work_folder_name',
            'work_folder_parent_id',
            'work_folder_parent_name',
            'work_folder_summary',
            'work_folder_type',
        ] as $key) {
            unset($metadata[$key]);
        }

        return $metadata;
    }
}
