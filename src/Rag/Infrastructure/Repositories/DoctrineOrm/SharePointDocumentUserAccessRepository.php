<?php

declare(strict_types=1);

namespace Rag\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Doctrine\UuidBinaryType;
use Rag\Domain\Entities\RagRemoteDocumentEntity;
use Rag\Domain\Entities\SharePointDocumentUserAccessEntity;
use Rag\Domain\Repositories\SharePointDocumentUserAccessRepositoryInterface;
use Shared\Domain\ValueObjects\Id;

final readonly class SharePointDocumentUserAccessRepository implements SharePointDocumentUserAccessRepositoryInterface
{
    public function __construct(private EntityManagerInterface $em) {}

    public function add(SharePointDocumentUserAccessEntity $decision): void
    {
        $this->em->persist($decision);
    }

    public function find(Id $workspaceId, RagRemoteDocumentEntity $document, Id $userId): ?SharePointDocumentUserAccessEntity
    {
        return $this->em->getRepository(SharePointDocumentUserAccessEntity::class)->findOneBy([
            'workspace' => $workspaceId,
            'document' => $document,
            'user' => $userId,
        ]);
    }

    public function deleteForUser(Id $workspaceId, Id $userId): void
    {
        $this->em->createQueryBuilder()->delete(SharePointDocumentUserAccessEntity::class, 'a')
            ->where('a.workspace = :workspace')->andWhere('a.user = :user')
            ->setParameter('workspace', $workspaceId->getValue(), UuidBinaryType::NAME)
            ->setParameter('user', $userId->getValue(), UuidBinaryType::NAME)
            ->getQuery()->execute();
    }

    public function findForDocuments(Id $workspaceId, array $documents, Id $userId): array
    {
        if ($documents === []) { return []; }
        return $this->em->createQueryBuilder()->select('a')
            ->from(SharePointDocumentUserAccessEntity::class, 'a')
            ->where('a.workspace = :workspace')->andWhere('a.user = :user')
            ->andWhere('a.document IN (:documents)')
            ->setParameter('workspace', $workspaceId->getValue(), UuidBinaryType::NAME)
            ->setParameter('user', $userId->getValue(), UuidBinaryType::NAME)
            ->setParameter('documents', array_map(static fn(RagRemoteDocumentEntity $document): string =>
                $document->getId()->getValue()->getBytes(), $documents), \Doctrine\DBAL\ArrayParameterType::BINARY)
            ->getQuery()->getResult();
    }
}
