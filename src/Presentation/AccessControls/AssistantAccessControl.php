<?php

declare(strict_types=1);

namespace Presentation\AccessControls;

use Ai\Domain\ValueObjects\Visibility;
use Assistant\Application\Commands\ReadAssistantCommand;
use Assistant\Domain\Entities\AssistantEntity;
use Assistant\Domain\Exceptions\AssistantNotFoundException;
use Assistant\Domain\ValueObjects\Status;
use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;

class AssistantAccessControl
{
    public function __construct(
        private Dispatcher $dispatcher,
        private WorkspaceModelAccessService $modelAccess,
    ) {
    }

    public function isGranted(
        Permission $permission,
        UserEntity $user,
        string|AssistantEntity $assistant
    ): bool {
        if (is_string($assistant)) {
            $assistant = $this->getItem($assistant);
        }

        $isGranted = match ($permission) {
            Permission::ASSISTANT_DELETE => $this->canDelete($user, $assistant),
            Permission::ASSISTANT_EDIT => $this->canEdit($user, $assistant),
            Permission::ASSISTANT_USE => $this->canUse($user, $assistant),
            default =>  false
        };

        return $isGranted;
    }

    public function denyUnlessGranted(
        Permission $permission,
        UserEntity $user,
        string|AssistantEntity $assistant
    ): void {
        if (is_string($assistant)) {
            $assistant = $this->getItem($assistant);
        }

        if ($permission === Permission::ASSISTANT_USE) {
            if (!$this->isVisibilityAccessible($user, $assistant)) {
                throw new NotFoundException();
            }

            if ($assistant->getStatus() !== Status::ACTIVE) {
                throw new HttpException(
                    'Cet assistant est inactif.',
                    StatusCode::FORBIDDEN,
                    errorCode: 'assistant_inactive'
                );
            }

            if (!$this->isPlanGranted($user, $assistant)) {
                throw new HttpException(
                    'Cet assistant n’est pas inclus dans votre forfait.',
                    StatusCode::FORBIDDEN,
                    errorCode: 'assistant_not_granted'
                );
            }

            return;
        }

        if (!$this->isGranted($permission, $user, $assistant)) {
            if (
                !$this->isSameWorkspace($user, $assistant)
                || !$this->isVisibilityAccessible($user, $assistant)
            ) {
                throw new NotFoundException();
            }

            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }
    }

    private function canDelete(
        UserEntity $user,
        AssistantEntity $assistant
    ): bool {
        $ws = $assistant->getWorkspace();
        $owner = $assistant->getUser();

        if (!$owner || !$ws || !$this->isSameWorkspace($user, $assistant)) {
            // This is either a system assistant or belongs to someone else.
            return false;
        }

        if ($owner->getId()->equals($user->getId())) {
            // Assistant owners can delete their assistants.
            return true;
        }

        if ($ws->getOwner()->getId()->equals($user->getId())) {
            // Workspace admins can delete any assistant.
            return true;
        }

        return false;
    }

    private function canEdit(
        UserEntity $user,
        AssistantEntity $assistant
    ): bool {
        $ws = $assistant->getWorkspace();
        $owner = $assistant->getUser();

        if (!$owner || !$ws || !$this->isSameWorkspace($user, $assistant)) {
            // This is either a system assistant or belongs to someone else.
            return false;
        }

        if ($owner->getId()->equals($user->getId())) {
            // Assistant owners can edit their assistants.
            return true;
        }

        return false;
    }

    private function canUse(
        UserEntity $user,
        AssistantEntity $assistant
    ): bool {
        return $assistant->getStatus() === Status::ACTIVE
            && $this->isVisibilityAccessible($user, $assistant)
            && $this->isPlanGranted($user, $assistant);
    }

    private function isVisibilityAccessible(
        UserEntity $user,
        AssistantEntity $assistant
    ): bool {
        $ws = $assistant->getWorkspace();
        $owner = $assistant->getUser();
        $visibility = $assistant->getVisibility();

        if ($visibility === Visibility::PUBLIC) {
            return true;
        }

        if (!$ws || !$this->isSameWorkspace($user, $assistant)) {
            return false;
        }

        if ($visibility === Visibility::WORKSPACE) {
            return $ws->hasUser($user);
        }

        return $visibility === Visibility::PRIVATE
            && $owner?->getId()->equals($user->getId());
    }

    private function isPlanGranted(
        UserEntity $user,
        AssistantEntity $assistant
    ): bool {
        $workspace = $user->getCurrentWorkspace();
        $subscription = $workspace->getSubscription();

        if (!$subscription) {
            return false;
        }

        $config = $subscription->getPlan()->getConfig();
        $assistantWorkspace = $assistant->getWorkspace();
        $isWorkspaceCustom = $assistant->getUser() !== null
            && $assistantWorkspace !== null
            && $assistantWorkspace->getId()->equals($workspace->getId());

        if ($isWorkspaceCustom) {
            if (!$config->chat->isEnabled || $config->chat->cap === 0) {
                return false;
            }
        } else {
            $allowed = $config->assistants;
            if (
                $allowed !== null
                && !in_array((string) $assistant->getId(), $allowed, true)
            ) {
                return false;
            }
        }

        $model = $assistant->getModel()->value;

        return !$model || $this->modelAccess->isAccessible(
            $workspace,
            $model,
            'llm'
        );
    }

    private function isSameWorkspace(
        UserEntity $user,
        AssistantEntity $assistant
    ): bool {
        return $assistant->getWorkspace()?->getId()->equals(
            $user->getCurrentWorkspace()->getId()
        ) ?? false;
    }

    private function getItem(string $id): AssistantEntity
    {
        try {
            $cmd = new ReadAssistantCommand($id);

            /** @var AssistantEntity */
            $item = $this->dispatcher->dispatch($cmd);
        } catch (AssistantNotFoundException $th) {
            throw new NotFoundException(previous: $th);
        }

        return $item;
    }
}
