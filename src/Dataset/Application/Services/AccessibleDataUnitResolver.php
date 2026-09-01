<?php

declare(strict_types=1);

namespace Dataset\Application\Services;

use Ai\Domain\ValueObjects\Visibility;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Dataset\Domain\Exceptions\DataUnitNotFoundException;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class AccessibleDataUnitResolver
{
    public function __construct(
        private DataUnitRepositoryInterface $repo
    ) {
    }

    public function resolve(
        string|Id|null $id,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): ?AbstractDataUnitEntity {
        if (!$id) {
            return null;
        }

        try {
            $id = is_string($id) ? new Id($id) : $id;
        } catch (Throwable) {
            return null;
        }

        try {
            $unit = $this->repo->ofId($id);
        } catch (DataUnitNotFoundException) {
            return null;
        }

        return $this->isAccessible($unit, $workspace, $user)
            ? $unit
            : null;
    }

    public function isAccessible(
        AbstractDataUnitEntity $unit,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): bool {
        $visibility = $unit->getVisibility();
        if ($visibility === Visibility::PUBLIC) {
            return true;
        }

        $unitWorkspace = $unit->getWorkspace();
        if (
            !$unitWorkspace
            || !$unitWorkspace->getId()->equals($workspace->getId())
        ) {
            return false;
        }

        if ($visibility === Visibility::WORKSPACE) {
            return true;
        }

        return $visibility === Visibility::PRIVATE
            && $unit->getUser()?->getId()->equals($user->getId()) === true;
    }
}
