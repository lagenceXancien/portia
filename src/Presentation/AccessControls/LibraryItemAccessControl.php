<?php

declare(strict_types=1);

namespace Presentation\AccessControls;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Visibility;
use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

class LibraryItemAccessControl
{
    public const DELETE = 'delete';

    public function __construct(
        private Dispatcher $dispatcher,
        private ?LibraryItemReadPolicy $readPolicy = null,
    ) {
    }

    public function isGranted(
        Permission $permission,
        UserEntity $user,
        string|AbstractLibraryItemEntity $item
    ): bool {
        if (is_string($item)) {
            $item = $this->getItem($item);
        }

        $isGranted = match ($permission) {
            Permission::LIBRARY_ITEM_DELETE => $this->canDelete($user, $item),
            Permission::LIBRARY_ITEM_EDIT => $this->canEdit($user, $item),
            Permission::LIBRARY_ITEM_READ => $this->canRead($user, $item),
            default =>  false
        };

        return $isGranted;
    }

    public function denyUnlessGranted(
        Permission $permission,
        UserEntity $user,
        string|AbstractLibraryItemEntity $item
    ): void {
        if (is_string($item)) {
            $item = $this->getItem($item);
        }

        if (!$this->isGranted($permission, $user, $item)) {
            // Do not disclose the existence of another tenant's resources.
            if (
                $permission === Permission::LIBRARY_ITEM_READ
                || !$this->isCurrentWorkspace($user, $item)
            ) {
                throw new NotFoundException();
            }

            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }
    }

    private function canRead(
        UserEntity $user,
        AbstractLibraryItemEntity $item
    ): bool {
        return ($this->readPolicy ??= new LibraryItemReadPolicy())
            ->isGranted($user, $item);
    }

    private function canEdit(
        UserEntity $user,
        AbstractLibraryItemEntity $item
    ): bool {
        if (
            $item->hasMeta('coach_runtime')
            || !$this->isCurrentWorkspace($user, $item)
        ) {
            return false;
        }

        if ($this->isOwner($user, $item)) {
            return true;
        }

        return $item->getVisibility() === Visibility::WORKSPACE
            && $this->isWorkspaceMember($user, $item);
    }

    private function canDelete(
        UserEntity $user,
        AbstractLibraryItemEntity $item
    ): bool {
        if (
            $item->hasMeta('coach_runtime')
            || !$this->isCurrentWorkspace($user, $item)
        ) {
            return false;
        }

        return $this->isOwner($user, $item)
            || $this->isWorkspaceOwner($user, $item);
    }

    private function isOwner(
        UserEntity $user,
        AbstractLibraryItemEntity $item
    ): bool {
        return $item->getUser()->getId()->getValue()->toString()
            === $user->getId()->getValue()->toString();
    }

    private function isWorkspaceOwner(
        UserEntity $user,
        AbstractLibraryItemEntity $item
    ): bool {
        return $item->getWorkspace()->getOwner()->getId()->getValue()->toString()
            === $user->getId()->getValue()->toString();
    }

    private function isWorkspaceMember(
        UserEntity $user,
        AbstractLibraryItemEntity $item
    ): bool {
        if ($this->isWorkspaceOwner($user, $item)) {
            return true;
        }

        foreach ($item->getWorkspace()->getUsers() as $member) {
            if (
                $member->getId()->getValue()->toString()
                === $user->getId()->getValue()->toString()
            ) {
                return true;
            }
        }

        return false;
    }

    private function isCurrentWorkspace(
        UserEntity $user,
        AbstractLibraryItemEntity $item
    ): bool {
        return $item->getWorkspace()->getId()->equals(
            $user->getCurrentWorkspace()->getId()
        );
    }

    private function getItem(string $id): AbstractLibraryItemEntity
    {
        try {
            $cmd = new ReadLibraryItemCommand($id);

            /** @var AbstractLibraryItemEntity */
            $item = $this->dispatcher->dispatch($cmd);
        } catch (LibraryItemNotFoundException) {
            // Missing and unauthorized resources deliberately share the same
            // response shape and message.
            throw new NotFoundException();
        }

        return $item;
    }
}
