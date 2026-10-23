<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Tasks;

use Access\Domain\ValueObjects\AccessPolicyMode;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\Validation\ValidationException;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use WorkFolder\Domain\Entities\WorkFolderEntity;

/**
 * Who may be given a task (trou n°8): a member of the workspace who can read the folder.
 * Anyone else is refused; to add someone, share the folder with them first.
 */
class TaskAssignee
{
    public function __construct(private UserRepositoryInterface $users)
    {
    }

    public function resolve(mixed $id, WorkFolderEntity $folder): ?UserEntity
    {
        if ($id === null || $id === '') {
            return null;
        }

        try {
            $user = $this->users->ofId(new Id((string) $id));
        } catch (Throwable $th) {
            throw new ValidationException('Unknown person.', 'assignee_id', previous: $th);
        }

        if (!$this->canBeAssigned($user, $folder)) {
            throw new ValidationException('This person cannot see the folder. Share it with them first.', 'assignee_id');
        }

        return $user;
    }

    /** @return list<UserEntity> the workspace members who can read the folder, the order of the workspace */
    public function candidates(WorkFolderEntity $folder): array
    {
        $workspace = $folder->getWorkspace();
        $people = [$workspace->getOwner()];
        foreach ($workspace->getUsers() as $user) {
            $people[] = $user;
        }

        $seen = [];
        $candidates = [];
        foreach ($people as $user) {
            $key = (string) $user->getId();
            if (isset($seen[$key]) || !$this->canBeAssigned($user, $folder)) {
                continue;
            }
            $seen[$key] = true;
            $candidates[] = $user;
        }

        return $candidates;
    }

    public function canBeAssigned(UserEntity $user, WorkFolderEntity $folder): bool
    {
        $workspace = $folder->getWorkspace();
        if (!$workspace->hasUser($user) && !$workspace->getOwner()->getId()->equals($user->getId())) {
            return false;
        }

        $access = AccessPolicyMode::current() === AccessPolicyMode::ENFORCE
            ? \Application::make(WorkFolderAccessControl::class)
            : new WorkFolderAccessControl();

        return $access->isGranted(Permission::WORK_FOLDER_READ, $user, $folder);
    }
}
