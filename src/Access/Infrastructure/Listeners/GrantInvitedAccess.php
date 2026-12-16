<?php

declare(strict_types=1);

namespace Access\Infrastructure\Listeners;

use Access\Application\Services\AccessGrantManager;
use Access\Domain\ValueObjects\AccessRole;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Domain\Events\InvitationAcceptedEvent;

/**
 * The access an invitation promised, granted once the person joins (« Projets », 18/11), in the name of who invited:
 * if they may no longer share it, the person simply joins the workspace without it.
 */
final class GrantInvitedAccess
{
    public function __construct(
        private AccessGrantManager $grants,
        private UserRepositoryInterface $users,
        private WorkFolderRepositoryInterface $folders,
    ) {
    }

    public function __invoke(InvitationAcceptedEvent $event): void
    {
        foreach ($event->access as $promise) {
            if (($promise['type'] ?? '') !== 'work_folder') {
                continue;
            }
            try {
                $folder = $this->folders->ofId(new Id((string) $promise['id']));
                $by = $this->users->ofId(new Id((string) $promise['by']));
                $role = AccessRole::from(strtolower((string) $promise['role']));
                if (!$by instanceof UserEntity || !$folder->getWorkspace()->getId()->equals($event->workspace->getId())) {
                    continue;
                }
                $this->grants->setUserGrant($by, $folder, $event->user, $role);
            } catch (Throwable $error) {
                // Joining the workspace must never fail on a promise that no longer holds.
                error_log('invited access: ' . $error->getMessage());
            }
        }
    }
}
