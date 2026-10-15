<?php
declare(strict_types=1);
namespace Microsoft\Application\Graph;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
final class DelegatedWriteContextFactory
{
    public function __construct(private MicrosoftWorkspaceIdentityRepositoryInterface $identities) {}
    public function create(Id $workspaceId, SharePointBindingEntity $binding, UserEntity $actor): GraphSecurityContext
    {
        $connection = $binding->getSite()->getConnection();
        $identity = $this->identities->findForWorkspaceConnectionAndUser($workspaceId, $connection, $actor);
        $clientId = $connection->getDelegatedClientId();
        if (!$binding->getWorkspace()->getId()->equals($workspaceId) || !$identity || !$identity->isActive() || $clientId === null) { throw new \DomainException('Microsoft delegated identity unavailable.'); }
        return new GraphSecurityContext($workspaceId, $connection->getId(), $connection->getTenantId(), $clientId, GraphAccessMode::DELEGATED, 'write', $identity->getObjectId());
    }
}
