<?php

declare(strict_types=1);

namespace Presentation\AccessControls;

use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Preset\Application\Commands\ReadPresetCommand;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Exceptions\PresetNotFoundException;
use Preset\Domain\ValueObjects\Scope;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

class PresetAccessControl
{
    public function __construct(
        private Dispatcher $dispatcher
    ) {
    }

    public function isGranted(
        Permission $permission,
        UserEntity $user,
        string|PresetEntity $preset
    ): bool {
        if (is_string($preset)) {
            $preset = $this->getItem($preset);
        }

        return match ($permission) {
            Permission::PRESET_DELETE => $this->canDelete($user, $preset),
            Permission::PRESET_EDIT => $this->canEdit($user, $preset),
            Permission::PRESET_READ,
            Permission::PRESET_USE => $this->canRead($user, $preset),
            default => false,
        };
    }

    public function denyUnlessGranted(
        Permission $permission,
        UserEntity $user,
        string|PresetEntity $preset
    ): void {
        if (!$this->isGranted($permission, $user, $preset)) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }
    }

    private function canRead(UserEntity $user, PresetEntity $preset): bool
    {
        return match ($preset->getScope()) {
            Scope::SYSTEM => true,
            Scope::USER => $preset->getUser()?->getId()->equals($user->getId()) ?? false,
            Scope::WORKSPACE => $this->isWorkspaceMember($user, $preset),
        };
    }

    private function canEdit(UserEntity $user, PresetEntity $preset): bool
    {
        if ($preset->getScope() === Scope::SYSTEM) {
            return false;
        }

        if ($preset->getUser()?->getId()->equals($user->getId())) {
            return true;
        }

        return $preset->getScope() === Scope::WORKSPACE
            && $preset->getWorkspace()?->getOwner()->getId()->equals($user->getId()) === true;
    }

    private function canDelete(UserEntity $user, PresetEntity $preset): bool
    {
        return $this->canEdit($user, $preset);
    }

    private function isWorkspaceMember(UserEntity $user, PresetEntity $preset): bool
    {
        $workspace = $preset->getWorkspace();
        if (!$workspace) {
            return false;
        }

        if ($workspace->getOwner()->getId()->equals($user->getId())) {
            return true;
        }

        foreach ($workspace->getUsers() as $member) {
            if ($member->getId()->equals($user->getId())) {
                return true;
            }
        }

        return false;
    }

    private function getItem(string $id): PresetEntity
    {
        try {
            /** @var PresetEntity */
            return $this->dispatcher->dispatch(new ReadPresetCommand($id));
        } catch (PresetNotFoundException $th) {
            throw new NotFoundException(previous: $th);
        }
    }
}
