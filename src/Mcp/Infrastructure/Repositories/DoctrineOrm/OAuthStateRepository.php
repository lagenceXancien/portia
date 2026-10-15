<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\ORM\EntityManagerInterface;
use Mcp\Domain\Entities\OAuthStateEntity;
use Mcp\Domain\Repositories\OAuthStateRepositoryInterface;
use Mcp\Domain\ValueObjects\StateToken;
use Override;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;

class OAuthStateRepository extends AbstractRepository implements
    OAuthStateRepositoryInterface
{
    private const ENTITY_CLASS = OAuthStateEntity::class;
    private const ALIAS = 'oauth_state';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(OAuthStateEntity $state): static
    {
        $this->em->persist($state);
        return $this;
    }

    #[Override]
    public function remove(OAuthStateEntity $state): static
    {
        $this->em->remove($state);
        return $this;
    }

    #[Override]
    public function ofState(StateToken $state): ?OAuthStateEntity
    {
        $object = $this->em->getRepository(self::ENTITY_CLASS)
            ->findOneBy(['state.value' => $state->value]);

        return $object instanceof OAuthStateEntity ? $object : null;
    }
}
