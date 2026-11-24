<?php

declare(strict_types=1);

namespace Microsoft\Application\Identity;

use Microsoft\Application\Graph\GraphCapability;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\Graph\GraphClientInterface;
use Microsoft\Application\Graph\GraphRequest;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Repositories\MicrosoftGroupRoleBindingRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * What Portia reads in a tenant's directory with its Service application
 * (trou n°4): a person's groups and whether their account still exists.
 * Read-only: User.Read.All and GroupMember.Read.All, granted by the tenant.
 */
final class MicrosoftDirectory
{
    private const LEVELS = ['viewer' => 1, 'editor' => 2, 'manager' => 3];

    public function __construct(
        private GraphClientInterface $graph,
        private MicrosoftTenantConnectionRepositoryInterface $connections,
        private MicrosoftGroupRoleBindingRepositoryInterface $bindings,
    ) {
    }

    /**
     * The active connections of a tenant whose workspace bound at least one group.
     *
     * @return iterable<array{0:MicrosoftTenantConnectionEntity,1:array<string,WorkspaceMembershipRole>}>
     */
    public function boundConnections(string $tenantId): iterable
    {
        foreach ($this->connections->listActive(100) as $connection) {
            $sameTenant = strtolower($connection->getTenantId()->value) === strtolower($tenantId);
            if (!$sameTenant || $connection->getServiceClientId() === null) {
                continue;
            }
            $bound = [];
            $workspaceId = $connection->getWorkspace()->getId();
            foreach ($this->bindings->forWorkspaceConnection($workspaceId, $connection) as $binding) {
                $bound[strtolower($binding->getGroupObjectId()->value)] = $binding->getRole();
            }
            if ($bound !== []) {
                yield [$connection, $bound];
            }
        }
    }

    /**
     * The highest role bound to one of the person's groups, nested groups included.
     *
     * @param array<string,WorkspaceMembershipRole> $bound
     */
    public function roleOf(
        MicrosoftTenantConnectionEntity $connection,
        array $bound,
        string $objectId,
    ): ?WorkspaceMembershipRole {
        $groups = $this->graph->paginate(
            $this->context($connection, 'directory_groups'),
            GraphCapability::DIRECTORY,
            new GraphRequest('GET', '/v1.0/users/' . rawurlencode($objectId)
                . '/transitiveMemberOf/microsoft.graph.group?$select=id'),
        );
        $best = null;
        foreach (array_column($groups, 'id') as $group) {
            $role = $bound[strtolower((string) $group)] ?? null;
            $current = $best === null ? 0 : self::LEVELS[$best->value];
            if ($role !== null && self::LEVELS[$role->value] > $current) {
                $best = $role;
            }
        }

        return $best;
    }

    /** Only a definite « not found » or a disabled account counts; an outage says nothing. */
    public function hasLeft(MicrosoftTenantConnectionEntity $connection, string $objectId): bool
    {
        try {
            $account = $this->graph->request(
                $this->context($connection, 'directory_accounts'),
                GraphCapability::DIRECTORY,
                new GraphRequest('GET', '/v1.0/users/' . rawurlencode($objectId) . '?$select=id,accountEnabled'),
            )->json();
        } catch (GraphClientException $error) {
            return $error->httpStatus === 404;
        }

        return ($account['accountEnabled'] ?? true) === false;
    }

    private function context(MicrosoftTenantConnectionEntity $connection, string $family): GraphSecurityContext
    {
        return new GraphSecurityContext(
            $connection->getWorkspace()->getId(),
            $connection->getId(),
            $connection->getTenantId(),
            $connection->getServiceClientId(),
            GraphAccessMode::SERVICE,
            $family,
        );
    }
}
