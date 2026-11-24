<?php

declare(strict_types=1);

namespace Microsoft\Application\Administration;

use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Microsoft\Application\Onboarding\OnboardingPolicy;
use Microsoft\Domain\Entities\MicrosoftGroupRoleBindingEntity;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Repositories\MicrosoftGroupRoleBindingRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;
use Microsoft\Application\Security\TokenVaultInterface;
use Microsoft\Domain\Repositories\DelegatedCredentialRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftSelectedGrantRepositoryInterface;

final readonly class MicrosoftTenantAdministrationService
{
    public function __construct(
        private MicrosoftTenantConnectionRepositoryInterface $connections,
        private MicrosoftGroupRoleBindingRepositoryInterface $bindings,
        private OnboardingPolicy $policy,
        private EntityManagerInterface $em,
        private ?SecurityAuditTrail $audit = null,
        private ?DelegatedCredentialRepositoryInterface $delegatedCredentials = null,
        private ?MicrosoftSelectedGrantRepositoryInterface $selectedGrants = null,
        private ?TokenVaultInterface $tokenVault = null,
    ) {
    }

    public function putGroupBinding(
        WorkspaceEntity $workspace,
        UserEntity $operator,
        Id $connectionId,
        MicrosoftObjectId $groupId,
        WorkspaceMembershipRole $role,
    ): MicrosoftGroupRoleBindingEntity {
        $this->policy->assertOperator($workspace, $operator);
        $connection = $this->connection($workspace, $connectionId);
        $binding = $this->bindings->findForWorkspaceConnectionAndGroup(
            $workspace->getId(),
            $connection,
            $groupId,
        );
        if ($binding === null) {
            $binding = new MicrosoftGroupRoleBindingEntity(
                $workspace,
                $connection,
                $groupId,
                $role,
            );
            $this->bindings->add($binding);
        } else {
            $binding->changeRole($role);
        }

        $this->audit('microsoft.group_binding_changed', $workspace, $operator, $connection, [
            'role' => $role->value,
        ]);
        return $binding;
    }

    /** A group no longer gives a role (27/10): there was no way to take a binding back. */
    public function removeGroupBinding(
        WorkspaceEntity $workspace,
        UserEntity $operator,
        Id $connectionId,
        MicrosoftObjectId $groupId,
    ): bool {
        $this->policy->assertOperator($workspace, $operator);
        $connection = $this->connection($workspace, $connectionId);
        $binding = $this->bindings->findForWorkspaceConnectionAndGroup($workspace->getId(), $connection, $groupId);
        if ($binding === null) {
            return false;
        }
        $this->bindings->remove($binding);
        $this->audit('microsoft.group_binding_removed', $workspace, $operator, $connection, []);

        return true;
    }

    public function suspend(
        WorkspaceEntity $workspace,
        UserEntity $operator,
        Id $connectionId,
    ): MicrosoftTenantConnectionEntity {
        $this->policy->assertOperator($workspace, $operator);
        $connection = $this->connection($workspace, $connectionId);
        $this->em->wrapInTransaction(static fn() => $connection->suspend());
        $this->audit('microsoft.connection_suspended', $workspace, $operator, $connection);
        return $connection;
    }

    public function disconnect(
        WorkspaceEntity $workspace,
        UserEntity $operator,
        Id $connectionId,
    ): MicrosoftTenantConnectionEntity {
        $this->policy->assertOperator($workspace, $operator);
        $connection = $this->connection($workspace, $connectionId);
        // Revoke the connection first: even if secret destruction later fails,
        // the next local checkpoint denies every Graph call.
        $connection->revoke();
        $this->em->flush();
        foreach (
            $this->delegatedCredentials?->listForWorkspaceConnection(
                $workspace->getId(),
                $connection->getId(),
            ) ?? [] as $credential
        ) {
            if ($this->tokenVault !== null) {
                $this->tokenVault->revoke($workspace->getId(), $credential);
            } else {
                $credential->revoke();
            }
        }
        foreach (
            $this->selectedGrants?->listForWorkspaceConnection(
                $workspace->getId(),
                $connection->getId(),
            ) ?? [] as $grant
        ) {
            $grant->revoke();
        }
        $this->em->flush();
        $this->audit('microsoft.connection_revoked', $workspace, $operator, $connection);
        return $connection;
    }

    private function connection(
        WorkspaceEntity $workspace,
        Id $connectionId,
    ): MicrosoftTenantConnectionEntity {
        $connection = $this->connections->findForWorkspaceAndId(
            $workspace->getId(),
            $connectionId,
        );
        if ($connection === null) {
            throw new DomainException('Microsoft tenant connection was not found.');
        }
        return $connection;
    }

    /** @param array<string,bool|int|float|string|null> $metadata */
    private function audit(
        string $event,
        WorkspaceEntity $workspace,
        UserEntity $operator,
        MicrosoftTenantConnectionEntity $connection,
        array $metadata = [],
    ): void {
        $this->audit?->recordBestEffort(
            $event,
            'success',
            'user',
            (string) $operator->getId(),
            'microsoft_connection',
            (string) $connection->getId(),
            (string) $workspace->getId(),
            $metadata,
        );
    }
}
