<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\ORM\EntityManagerInterface;
use Mcp\Domain\Entities\ToolEntity;
use Mcp\Domain\Repositories\ToolRepositoryInterface;
use Mcp\Domain\ValueObjects\ToolKey;
use Override;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;

class ToolRepository extends AbstractRepository implements
    ToolRepositoryInterface
{
    private const ENTITY_CLASS = ToolEntity::class;
    private const ALIAS = 'tool';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function ofKey(ToolKey $toolKey): ?ToolEntity
    {
        $object = $this->em->getRepository(self::ENTITY_CLASS)
            ->findOneBy(['toolKey.value' => $toolKey->value]);

        return $object instanceof ToolEntity ? $object : null;
    }
}
