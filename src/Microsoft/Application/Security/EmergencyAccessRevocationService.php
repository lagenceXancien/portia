<?php

declare(strict_types=1);

namespace Microsoft\Application\Security;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\MicrosoftWorkspaceIdentityEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Entities\WorkspaceMembershipEntity;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;
use Access\Domain\Services\AccessDecisionService;

final class EmergencyAccessRevocationService
{
    public function __construct(
        private EntityManagerInterface $em,
        private ?SecurityAuditTrail $audit = null,
        private ?AccessDecisionService $access = null,
    ) {
    }

    public function revokeIdentity(MicrosoftWorkspaceIdentityEntity $identity): void
    {
        $this->em->wrapInTransaction(static fn() => $identity->revoke());
    }

    public function revokeIdentityForReason(
        UserEntity $actor,
        MicrosoftWorkspaceIdentityEntity $identity,
        string $reason,
    ): void {
        $this->reason($reason);
        $this->em->wrapInTransaction(static fn() => $identity->revoke());
        $this->access?->invalidateCache();
        $this->record(
            $actor,
            'microsoft.emergency_identity_revoked',
            (string) $identity->getId(),
            (string) $identity->getWorkspace()->getId(),
            $reason,
        );
    }

    public function revokeMembership(WorkspaceMembershipEntity $membership): void
    {
        $this->em->wrapInTransaction(static fn() => $membership->revoke());
    }

    public function revokeConnection(MicrosoftTenantConnectionEntity $connection): void
    {
        $this->em->wrapInTransaction(static fn() => $connection->revoke());
    }

    public function revokeConnectionForReason(
        UserEntity $actor,
        MicrosoftTenantConnectionEntity $connection,
        string $reason,
    ): void {
        $this->reason($reason);
        $this->em->wrapInTransaction(static fn() => $connection->revoke());
        $this->access?->invalidateCache();
        $this->record(
            $actor,
            'microsoft.emergency_connection_revoked',
            (string) $connection->getId(),
            (string) $connection->getWorkspace()->getId(),
            $reason,
        );
    }

    public function revokeWorkspace(WorkspaceEntity $workspace): void
    {
        $this->em->wrapInTransaction(static fn() => $workspace->revokeAuthorizations());
    }

    public function revokeWorkspaceForReason(
        UserEntity $actor,
        WorkspaceEntity $workspace,
        string $reason,
    ): void {
        $this->reason($reason);
        $this->em->wrapInTransaction(static fn() => $workspace->revokeAuthorizations());
        $this->access?->invalidateCache();
        $this->record(
            $actor,
            'microsoft.emergency_workspace_revoked',
            (string) $workspace->getId(),
            (string) $workspace->getId(),
            $reason,
        );
    }

    private function reason(string $reason): void
    {
        if (mb_strlen(trim($reason)) < 8 || mb_strlen(trim($reason)) > 160) {
            throw new \DomainException('A bounded emergency revocation reason is required.');
        }
    }

    private function record(
        UserEntity $actor,
        string $event,
        string $subject,
        string $workspace,
        string $reason,
    ): void {
        $this->audit?->recordBestEffort(
            $event,
            'success',
            'user',
            (string) $actor->getId(),
            'microsoft_authorization',
            $subject,
            $workspace,
            ['reason_code' => substr(hash('sha256', trim($reason)), 0, 16)],
        );
    }
}
