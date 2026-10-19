<?php

declare(strict_types=1);

namespace Rag\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Doctrine\UuidBinaryType;
use Rag\Domain\Entities\RagRemoteDocumentEntity;
use Rag\Domain\Repositories\RagRemoteDocumentRepositoryInterface;
use Rag\Domain\ValueObjects\RagDocumentStatus;
use Shared\Domain\ValueObjects\Id;

final readonly class RagRemoteDocumentRepository implements RagRemoteDocumentRepositoryInterface
{
    public function __construct(private EntityManagerInterface $em)
    {
    }
    public function add(RagRemoteDocumentEntity $document): void
    {
        $this->em->persist($document);
    }
    public function findForWorkspaceAndId(Id $workspaceId, Id $id): ?RagRemoteDocumentEntity
    {
        return $this->em->getRepository(RagRemoteDocumentEntity::class)->findOneBy([
            'workspace' => $workspaceId,
            'id.value' => $id,
        ]);
    }
    public function findForWorkspaceItem(Id $workspaceId, Id $bindingId, string $itemId): ?RagRemoteDocumentEntity
    {
        return $this->em->getRepository(RagRemoteDocumentEntity::class)->findOneBy([
            'workspace' => $workspaceId,
            'binding' => $bindingId,
            'itemId' => $itemId,
        ]);
    }
    public function findForProvenance(Id $workspaceId, Id $provenanceId): ?RagRemoteDocumentEntity
    {
        return $this->em->getRepository(RagRemoteDocumentEntity::class)->findOneBy([
            'workspace' => $workspaceId,
            'provenance' => $provenanceId,
        ]);
    }
    public function listForWorkspace(Id $workspaceId, int $limit = 500): array
    {
        if ($limit < 1 || $limit > 1000) {
            return [];
        }
        /** @var list<RagRemoteDocumentEntity> */
        return $this->em->getRepository(RagRemoteDocumentEntity::class)->findBy(
            ['workspace' => $workspaceId],
            ['updatedAt' => 'DESC'],
            $limit,
        );
    }
    public function findReadyForWorkspace(Id $workspaceId, int $limit = 1000): array
    {
        // One extra row lets callers detect an unsupported corpus instead of
        // silently searching only its first thousand documents.
        if ($limit < 1 || $limit > 1001) {
            throw new \InvalidArgumentException('Managed RAG document query limit is invalid.');
        }
        /** @var list<RagRemoteDocumentEntity> */
        return $this->em->createQueryBuilder()
            ->select('document', 'binding', 'provenance', 'site', 'drive', 'connection')
            ->from(RagRemoteDocumentEntity::class, 'document')
            ->join('document.binding', 'binding')->join('document.provenance', 'provenance')
            ->join('binding.site', 'site')->join('binding.drive', 'drive')
            ->join('site.connection', 'connection')
            ->where('document.workspace = :workspace')->andWhere('document.status = :status')
            ->setParameter('workspace', $workspaceId->getValue(), UuidBinaryType::NAME)
            ->setParameter('status', RagDocumentStatus::READY->value)
            ->orderBy('document.updatedAt', 'DESC')->setMaxResults($limit)
            ->getQuery()->getResult();
    }
    public function findForWorkspaceAndProviderFiles(Id $workspaceId, array $providerFileIds): array
    {
        if ($providerFileIds === []) {
            return [];
        }
        /** @var list<RagRemoteDocumentEntity> */
        return $this->em->createQueryBuilder()
            ->select('document')
            ->from(RagRemoteDocumentEntity::class, 'document')
            ->join('document.workspace', 'workspace')
            ->where('workspace.id.value = :workspaceId')
            ->andWhere('document.providerFileId IN (:files)')
            ->setParameter('workspaceId', $workspaceId->getValue(), UuidBinaryType::NAME)
            ->setParameter(
                'files',
                array_values(array_unique($providerFileIds)),
                ArrayParameterType::STRING,
            )
            ->getQuery()->getResult();
    }
    public function listHeldForWithdrawnBindings(int $limit = 50): array
    {
        /** @var list<RagRemoteDocumentEntity> */
        return $this->em->createQueryBuilder()
            ->select('document', 'binding', 'provenance', 'site', 'drive', 'connection')
            ->from(RagRemoteDocumentEntity::class, 'document')
            ->join('document.binding', 'binding')->join('document.provenance', 'provenance')
            ->join('binding.site', 'site')->join('binding.drive', 'drive')
            ->join('site.connection', 'connection')
            ->where('binding.state IN (:withdrawn)')
            ->andWhere('document.status NOT IN (:gone)')
            ->setParameter('withdrawn', [
                \Microsoft\Domain\ValueObjects\SharePointResourceState::REVOKED->value,
                \Microsoft\Domain\ValueObjects\SharePointResourceState::DELETED->value,
            ], ArrayParameterType::STRING)
            ->setParameter('gone', [RagDocumentStatus::DELETED->value, RagDocumentStatus::DELETING->value], ArrayParameterType::STRING)
            ->setMaxResults(min(500, max(1, $limit)))
            ->getQuery()->getResult();
    }

    public function listForBinding(Id $workspaceId, Id $bindingId, int $limit = 2000): array
    {
        /** @var list<RagRemoteDocumentEntity> */
        return $this->em->getRepository(RagRemoteDocumentEntity::class)->findBy(
            ['workspace' => $workspaceId, 'binding' => $bindingId],
            ['updatedAt' => 'DESC'],
            min(5000, max(1, $limit)),
        );
    }
}
