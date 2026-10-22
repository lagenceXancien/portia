<?php

declare(strict_types=1);

namespace Microsoft\Application\Identity;

use Doctrine\ORM\EntityManagerInterface;
use User\Domain\Entities\FederatedIdentityEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * Once a night, an account deleted or disabled in Microsoft loses the
 * workspaces whose owner bound groups (trou n°4). An outage removes nobody.
 */
final class MicrosoftDepartures
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MicrosoftDirectory $directory,
        private WorkspaceMembershipRepositoryInterface $memberships,
    ) {
    }

    /** @return int how many accesses were removed */
    public function remove(): int
    {
        $removed = 0;
        $identities = $this->entityManager->getRepository(FederatedIdentityEntity::class)
            ->findBy(['provider' => 'microsoft']);
        foreach ($identities as $identity) {
            [$tenantId, $objectId] = explode(':', $identity->getSubject()) + [1 => ''];
            $user = $identity->getUser();
            foreach ($this->directory->boundConnections($tenantId) as [$connection]) {
                $workspace = $connection->getWorkspace();
                $isMember = $workspace->hasUser($user) && !$workspace->getOwner()->getId()->equals($user->getId());
                if (!$isMember || !$this->directory->hasLeft($connection, $objectId)) {
                    continue;
                }
                // The role record goes too: a later invitation starts again from the default editor.
                $membership = $this->memberships->findForWorkspaceAndUser($workspace->getId(), $user->getId());
                if ($membership !== null) {
                    $this->entityManager->remove($membership);
                }
                $workspace->removeUser($user);
                ++$removed;
            }
        }
        $this->entityManager->flush();

        return $removed;
    }
}
