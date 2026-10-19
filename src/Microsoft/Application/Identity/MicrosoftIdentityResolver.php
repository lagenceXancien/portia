<?php

declare(strict_types=1);

namespace Microsoft\Application\Identity;

use Microsoft\Application\Security\MicrosoftAuthenticationException;
use Microsoft\Application\Security\MicrosoftOidcClaims;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\MicrosoftWorkspaceIdentityEntity;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Application\Commands\ProvisionMicrosoftManagedUserCommand;
use Workspace\Domain\Entities\WorkspaceEntity;

final class MicrosoftIdentityResolver
{
    public function __construct(
        private MicrosoftWorkspaceIdentityRepositoryInterface $identities,
        private Dispatcher $dispatcher,
    ) {
    }

    public function findExisting(
        WorkspaceEntity $workspace,
        MicrosoftTenantConnectionEntity $connection,
        MicrosoftOidcClaims $claims,
    ): ?MicrosoftWorkspaceIdentityEntity {
        return $this->identities->findForWorkspaceConnectionAndObject(
            $workspace->getId(),
            $connection,
            $claims->objectId,
        );
    }

    public function resolve(
        WorkspaceEntity $workspace,
        MicrosoftTenantConnectionEntity $connection,
        MicrosoftOidcClaims $claims,
    ): MicrosoftWorkspaceIdentityEntity {
        if (!$connection->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new MicrosoftAuthenticationException(MicrosoftAuthenticationException::TENANT_MISMATCH);
        }
        if (!$connection->getTenantId()->equals($claims->tenantId)) {
            throw new MicrosoftAuthenticationException(MicrosoftAuthenticationException::TENANT_MISMATCH);
        }
        if (!$connection->isActive()) {
            throw new MicrosoftAuthenticationException(MicrosoftAuthenticationException::CONNECTION_SUSPENDED);
        }
        if (!$claims->hasAdmissionRole()) {
            throw new MicrosoftAuthenticationException(MicrosoftAuthenticationException::ROLE_MISSING);
        }

        $existing = $this->findExisting($workspace, $connection, $claims);
        if ($existing instanceof MicrosoftWorkspaceIdentityEntity) {
            return $existing;
        }

        /** @var \User\Domain\Entities\UserEntity $user */
        $user = $this->dispatcher->dispatch(new ProvisionMicrosoftManagedUserCommand(
            $claims->givenName,
            $claims->familyName,
        ));
        $identity = new MicrosoftWorkspaceIdentityEntity(
            $workspace,
            $connection,
            $user,
            $claims->objectId,
            $claims->displayName,
        );
        $this->identities->add($identity);
        return $identity;
    }
}
