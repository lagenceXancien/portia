<?php

declare(strict_types=1);

namespace Microsoft\Application\Identity;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Application\Graph\GraphCapability;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\Graph\GraphClientInterface;
use Microsoft\Application\Graph\GraphRequest;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Repositories\MicrosoftGroupRoleBindingRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Psr\Log\LoggerInterface;
use Throwable;
use User\Domain\Entities\FederatedIdentityEntity;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Entities\WorkspaceMembershipEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\WorkspaceMembershipOrigin;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * Microsoft groups give workspace roles (trou n°4, 22/10). At each Microsoft
 * sign-in a member gets the highest role bound to one of their groups; in no
 * bound group, they stay an editor. Each night, an account deleted or
 * disabled in Microsoft loses the workspace. Only workspaces whose owner bound
 * at least one group are concerned; the others keep their manual roles.
 */
final class MicrosoftGroupRoles
{
    private const LEVELS = ['viewer' => 1, 'editor' => 2, 'manager' => 3];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private GraphClientInterface $graph,
        private MicrosoftTenantConnectionRepositoryInterface $connections,
        private MicrosoftGroupRoleBindingRepositoryInterface $bindings,
        private WorkspaceMembershipRepositoryInterface $memberships,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /** Never blocks a sign-in: Microsoft unavailable leaves the roles as they were. */
    public function atSignIn(UserEntity $user, string $tenantId, string $objectId): void
    {
        foreach ($this->boundWorkspaces($tenantId) as [$workspace, $connection, $bound]) {
            if (!$this->isMember($workspace, $user)) {
                continue;
            }
            try {
                $groups = array_column($this->graph->paginate(
                    $this->context($workspace, $connection, 'directory_groups'),
                    GraphCapability::DIRECTORY,
                    new GraphRequest('GET', '/v1.0/users/' . rawurlencode($objectId)
                        . '/transitiveMemberOf/microsoft.graph.group?$select=id'),
                ), 'id');
                $this->apply($workspace, $connection, $user, self::highest($bound, $groups));
            } catch (Throwable $error) {
                $this->logger?->warning('microsoft_group_roles_unavailable', ['error_class' => $error::class]);
            }
        }
        $this->entityManager->flush();
    }

    /** @return int how many accesses were removed */
    public function removeDepartures(): int
    {
        $removed = 0;
        foreach ($this->microsoftIdentities() as $identity) {
            [$tenantId, $objectId] = explode(':', $identity->getSubject()) + [1 => ''];
            $user = $identity->getUser();
            foreach ($this->boundWorkspaces($tenantId) as [$workspace, $connection]) {
                if (!$this->isMember($workspace, $user) || !$this->hasLeft($workspace, $connection, $objectId)) {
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

    private function apply(
        WorkspaceEntity $workspace,
        MicrosoftTenantConnectionEntity $connection,
        UserEntity $user,
        ?WorkspaceMembershipRole $role,
    ): void {
        $membership = $this->memberships->findForWorkspaceAndUser($workspace->getId(), $user->getId());
        if ($role === null) {
            // In no bound group: the default editor role, not a removal (Yves, 22/10).
            if ($membership?->getOrigin() === WorkspaceMembershipOrigin::MICROSOFT) {
                $membership->synchronizeRole(WorkspaceMembershipRole::EDITOR);
            }

            return;
        }
        if ($membership === null) {
            $this->memberships->add(new WorkspaceMembershipEntity(
                $workspace,
                $user,
                $role,
                WorkspaceMembershipOrigin::MICROSOFT,
                $connection,
            ));

            return;
        }
        $membership->followMicrosoft($connection, $role);
    }

    private function hasLeft(
        WorkspaceEntity $workspace,
        MicrosoftTenantConnectionEntity $connection,
        string $objectId,
    ): bool {
        try {
            $account = $this->graph->request(
                $this->context($workspace, $connection, 'directory_accounts'),
                GraphCapability::DIRECTORY,
                new GraphRequest('GET', '/v1.0/users/' . rawurlencode($objectId) . '?$select=id,accountEnabled'),
            )->json();
        } catch (GraphClientException $error) {
            // Only a definite « not found » removes access; an outage removes nobody.
            return $error->httpStatus === 404;
        }

        return ($account['accountEnabled'] ?? true) === false;
    }

    /** @return iterable<array{0:WorkspaceEntity,1:MicrosoftTenantConnectionEntity,2:array<string,WorkspaceMembershipRole>}> */
    private function boundWorkspaces(string $tenantId): iterable
    {
        foreach ($this->connections->listActive(100) as $connection) {
            if (strtolower($connection->getTenantId()->value) !== strtolower($tenantId)
                || $connection->getServiceClientId() === null) {
                continue;
            }
            $workspace = $connection->getWorkspace();
            $bound = [];
            foreach ($this->bindings->forWorkspaceConnection($workspace->getId(), $connection) as $binding) {
                $bound[strtolower($binding->getGroupObjectId()->value)] = $binding->getRole();
            }
            if ($bound !== []) {
                yield [$workspace, $connection, $bound];
            }
        }
    }

    /**
     * @param array<string,WorkspaceMembershipRole> $bound
     * @param list<mixed> $groups
     */
    private static function highest(array $bound, array $groups): ?WorkspaceMembershipRole
    {
        $best = null;
        foreach ($groups as $group) {
            $role = $bound[strtolower((string) $group)] ?? null;
            if ($role !== null && self::LEVELS[$role->value] > ($best === null ? 0 : self::LEVELS[$best->value])) {
                $best = $role;
            }
        }

        return $best;
    }

    private function isMember(WorkspaceEntity $workspace, UserEntity $user): bool
    {
        return $workspace->hasUser($user) && !$workspace->getOwner()->getId()->equals($user->getId());
    }

    private function context(
        WorkspaceEntity $workspace,
        MicrosoftTenantConnectionEntity $connection,
        string $family,
    ): GraphSecurityContext {
        return new GraphSecurityContext(
            $workspace->getId(),
            $connection->getId(),
            $connection->getTenantId(),
            $connection->getServiceClientId(),
            GraphAccessMode::SERVICE,
            $family,
        );
    }

    /** @return iterable<FederatedIdentityEntity> */
    private function microsoftIdentities(): iterable
    {
        return $this->entityManager->getRepository(FederatedIdentityEntity::class)->findBy(['provider' => 'microsoft']);
    }
}
