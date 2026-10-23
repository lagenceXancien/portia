<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\ParameterType;
use Ai\Domain\Entities\ConversationEntity;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Domain\Entities\ViewEntity;
use Mcp\Domain\Exceptions\ViewNotFoundException;
use Mcp\Domain\Repositories\ViewRepositoryInterface;
use Override;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;

class ViewRepository extends AbstractRepository implements
    ViewRepositoryInterface
{
    private const ENTITY_CLASS = ViewEntity::class;
    private const ALIAS = 'view';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(ViewEntity $view): static
    {
        $this->em->persist($view);
        return $this;
    }

    #[Override]
    public function ofId(Id $id): ViewEntity
    {
        $object = $this->em->find(self::ENTITY_CLASS, $id);

        if ($object instanceof ViewEntity) {
            return $object;
        }

        throw new ViewNotFoundException($id);
    }

    #[Override]
    public function withContext(ConversationEntity $conversation, int $limit): array
    {
        /** @var list<ViewEntity> */
        return $this->em->createQueryBuilder()
            ->select(self::ALIAS)
            ->from(self::ENTITY_CLASS, self::ALIAS)
            ->where(self::ALIAS . '.conversation = :conversation')
            ->andWhere(self::ALIAS . '.contextUpdatedAt IS NOT NULL')
            ->setParameter(':conversation', $conversation->getId()->getValue()->getBytes(), ParameterType::BINARY)
            ->orderBy(self::ALIAS . '.contextUpdatedAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
