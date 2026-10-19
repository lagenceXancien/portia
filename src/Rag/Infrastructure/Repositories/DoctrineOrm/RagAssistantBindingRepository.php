<?php

declare(strict_types=1);

namespace Rag\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\ORM\EntityManagerInterface;
use Rag\Domain\Entities\RagAssistantBindingEntity;
use Rag\Domain\Repositories\RagAssistantBindingRepositoryInterface;
use Shared\Domain\ValueObjects\Id;

final readonly class RagAssistantBindingRepository implements RagAssistantBindingRepositoryInterface
{
    public function __construct(private EntityManagerInterface $em)
    {
    }
    public function add(RagAssistantBindingEntity $assistant): void
    {
        $this->em->persist($assistant);
    }
    public function findForWorkspace(Id $workspaceId): ?RagAssistantBindingEntity
    {
        return $this->em->getRepository(RagAssistantBindingEntity::class)->findOneBy(['workspace' => $workspaceId]);
    }
    public function findForWorkspaceAndName(Id $workspaceId, string $assistantName): ?RagAssistantBindingEntity
    {
        return $this->em->getRepository(RagAssistantBindingEntity::class)->findOneBy([
            'workspace' => $workspaceId,
            'assistantName' => $assistantName,
        ]);
    }
    public function listAll(int $limit = 200): array
    {
        if ($limit < 1 || $limit > 1000) {
            return [];
        }
        /** @var list<RagAssistantBindingEntity> */
        return $this->em->getRepository(RagAssistantBindingEntity::class)->findBy(
            [],
            ['updatedAt' => 'DESC'],
            $limit,
        );
    }
}
