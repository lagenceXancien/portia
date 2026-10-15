<?php

declare(strict_types=1);

namespace Rag\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\ORM\EntityManagerInterface;
use Rag\Domain\Entities\RagWorkspaceConnectionEntity;
use Rag\Domain\Repositories\RagWorkspaceConnectionRepositoryInterface;
use Rag\Domain\ValueObjects\RagProvider;
use Shared\Domain\ValueObjects\Id;

final readonly class RagWorkspaceConnectionRepository implements RagWorkspaceConnectionRepositoryInterface
{
    public function __construct(private EntityManagerInterface $em)
    {
    }
    public function add(RagWorkspaceConnectionEntity $connection): void
    {
        $this->em->persist($connection);
    }
    public function findForWorkspace(Id $workspaceId, RagProvider $provider): ?RagWorkspaceConnectionEntity
    {
        return $this->em->getRepository(RagWorkspaceConnectionEntity::class)->findOneBy([
            'workspace' => $workspaceId,
            'provider' => $provider,
        ]);
    }
    public function listAll(int $limit = 200): array
    {
        if ($limit < 1 || $limit > 1000) {
            return [];
        }
        /** @var list<RagWorkspaceConnectionEntity> */
        return $this->em->getRepository(RagWorkspaceConnectionEntity::class)->findBy(
            [],
            ['updatedAt' => 'DESC'],
            $limit,
        );
    }
    public function listEnabledAfter(?Id $afterId, int $limit = 50): array
    {
        if ($limit < 1 || $limit > 100) { throw new \InvalidArgumentException('Invalid RAG maintenance page size.'); }
        $query = $this->em->createQueryBuilder()->select('connection')->from(RagWorkspaceConnectionEntity::class, 'connection')
            ->where('connection.enabled = :enabled')->setParameter('enabled', true)
            ->orderBy('connection.id.value', 'ASC')->setMaxResults($limit);
        if ($afterId !== null) {
            $query->andWhere('connection.id.value > :after')->setParameter('after', $afterId->getValue(), \Ramsey\Uuid\Doctrine\UuidBinaryType::NAME);
        }
        return $query->getQuery()->getResult();
    }

}
