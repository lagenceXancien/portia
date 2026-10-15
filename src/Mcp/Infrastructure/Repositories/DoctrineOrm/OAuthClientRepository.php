<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\ORM\EntityManagerInterface;
use Mcp\Domain\Entities\OAuthClientEntity;
use Mcp\Domain\Repositories\OAuthClientRepositoryInterface;
use Mcp\Domain\ValueObjects\Issuer;
use Override;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;

class OAuthClientRepository extends AbstractRepository implements
    OAuthClientRepositoryInterface
{
    private const ENTITY_CLASS = OAuthClientEntity::class;
    private const ALIAS = 'oauth_client';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(OAuthClientEntity $client): static
    {
        $this->em->persist($client);
        return $this;
    }

    #[Override]
    public function ofIssuer(Issuer $issuer): ?OAuthClientEntity
    {
        $object = $this->em->getRepository(self::ENTITY_CLASS)
            ->findOneBy(['issuer.hash' => $issuer->hash]);

        return $object instanceof OAuthClientEntity ? $object : null;
    }
}
