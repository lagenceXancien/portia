<?php

declare(strict_types=1);

namespace Access\Application\Services;

use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Assistant\Domain\Entities\AssistantEntity;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Preset\Domain\Entities\PresetEntity;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;
use Voice\Domain\Entities\VoiceEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Exceptions\WorkspaceUserNotFoundException;
use Microsoft\Domain\Repositories\DelegatedCredentialRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Rag\Domain\Repositories\SharePointDocumentUserAccessRepositoryInterface;
use Ramsey\Uuid\Doctrine\UuidBinaryType;

final class WorkspaceMemberDepartureService
{
    /** @var array<class-string,string> */
    private const OWNERSHIP_FIELDS = [
        WorkFolderEntity::class => 'owner',
        AbstractLibraryItemEntity::class => 'user',
        AssistantEntity::class => 'user',
        PresetEntity::class => 'user',
        VisualStudioProjectEntity::class => 'user',
        VoiceEntity::class => 'user',
        AbstractDataUnitEntity::class => 'user',
        ClientPresentationEntity::class => 'user',
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private ResourceAccessGrantRepositoryInterface $grants,
        private SecurityAuditTrail $audit,
        private MicrosoftTenantConnectionRepositoryInterface $microsoftConnections,
        private MicrosoftWorkspaceIdentityRepositoryInterface $microsoftIdentities,
        private DelegatedCredentialRepositoryInterface $delegatedCredentials,
        private SharePointDocumentUserAccessRepositoryInterface $sharePointAccess,
    ) {
    }

    /** @return array{transferred:int,removed_grants:int} */
    public function remove(WorkspaceEntity $workspace, Id $memberId): array
    {
        if ($workspace->getOwner()->getId()->equals($memberId)) {
            throw new DomainException('Transfer workspace ownership before removing its owner.');
        }

        $member = $this->member($workspace, $memberId);
        $owner = $workspace->getOwner();
        $connection = $this->em->getConnection();

        return $connection->transactional(function () use ($workspace, $member, $owner): array {
            $transferred = 0;
            foreach (self::OWNERSHIP_FIELDS as $class => $field) {
                $transferred += $this->em->createQueryBuilder()
                    ->update($class, 'resource')
                    ->set('resource.' . $field, ':newOwner')
                    ->where('resource.workspace = :workspace')
                    ->andWhere('resource.' . $field . ' = :departing')
                    ->setParameter('newOwner', $owner->getId()->getValue(), UuidBinaryType::NAME)
                    ->setParameter('workspace', $workspace->getId()->getValue(), UuidBinaryType::NAME)
                    ->setParameter('departing', $member->getId()->getValue(), UuidBinaryType::NAME)
                    ->getQuery()
                    ->execute();
            }

            $removedGrants = $this->grants->removeDirectUser($workspace, $member->getId());
            $revokedMicrosoftIdentities = 0;
            foreach ($this->microsoftConnections->listForWorkspace($workspace->getId()) as $microsoftConnection) {
                $identity = $this->microsoftIdentities->findForWorkspaceConnectionAndUser(
                    $workspace->getId(),
                    $microsoftConnection,
                    $member,
                );
                if ($identity === null) {
                    continue;
                }
                $clientId = $microsoftConnection->getDelegatedClientId();
                if ($clientId !== null) {
                    $credential = $this->delegatedCredentials->findForWorkspaceIdentityAndApplication(
                        $workspace->getId(),
                        $microsoftConnection,
                        $identity,
                        $clientId,
                    );
                    $credential?->revoke();
                }
                $identity->revoke();
                ++$revokedMicrosoftIdentities;
            }
            $this->sharePointAccess->deleteForUser($workspace->getId(), $member->getId());
            $workspace->removeUser($member);
            $this->em->flush();

            $this->audit->recordBestEffort(
                'access.workspace_member_departure',
                'success',
                'system',
                null,
                'workspace_member',
                (string) $member->getId(),
                (string) $workspace->getId(),
                [
                    'transferred_resources' => $transferred,
                    'removed_direct_grants' => $removedGrants,
                    'revoked_microsoft_identities' => $revokedMicrosoftIdentities,
                ],
            );

            return ['transferred' => $transferred, 'removed_grants' => $removedGrants];
        });
    }

    private function member(WorkspaceEntity $workspace, Id $id): UserEntity
    {
        foreach ($workspace->getUsers() as $member) {
            if ($member->getId()->equals($id)) {
                return $member;
            }
        }

        throw new WorkspaceUserNotFoundException($id);
    }
}
