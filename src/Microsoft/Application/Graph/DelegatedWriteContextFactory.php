<?php
declare(strict_types=1);
namespace Microsoft\Application\Graph;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\ValueObjects\SharePointWriteTarget;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
final class DelegatedWriteContextFactory
{
    public function __construct(private MicrosoftWorkspaceIdentityRepositoryInterface $identities) {}
    /** As the person: their own Microsoft identity in this workspace, for a binding or a whole connected library. */
    public function create(Id $workspaceId, SharePointBindingEntity|SharePointWriteTarget $target, UserEntity $actor): GraphSecurityContext
    {
        $target = $target instanceof SharePointBindingEntity ? SharePointWriteTarget::ofBinding($target) : $target;
        $connection = $target->site()->getConnection();
        $identity = $this->identities->findForWorkspaceConnectionAndUser($workspaceId, $connection, $actor);
        $clientId = $connection->getDelegatedClientId();
        if (!$target->workspace->getId()->equals($workspaceId) || !$identity || !$identity->isActive() || $clientId === null) { throw new \DomainException('Microsoft delegated identity unavailable.'); }
        return new GraphSecurityContext($workspaceId, $connection->getId(), $connection->getTenantId(), $clientId, GraphAccessMode::DELEGATED, 'write', $identity->getObjectId());
    }
}
