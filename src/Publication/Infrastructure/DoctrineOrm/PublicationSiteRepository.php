<?php

declare(strict_types=1);

namespace Publication\Infrastructure\DoctrineOrm;

use Doctrine\ORM\EntityManagerInterface;
use Publication\Domain\Entities\PublicationSiteEntity;
use Publication\Domain\Repositories\PublicationSiteRepositoryInterface;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;

class PublicationSiteRepository extends AbstractRepository implements PublicationSiteRepositoryInterface
{
    private const ENTITY_CLASS = PublicationSiteEntity::class;
    private const ALIAS = 'publicationSite';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    public function add(PublicationSiteEntity $site): static
    {
        $this->em->persist($site);
        return $this;
    }

    public function ofId(Id $id): PublicationSiteEntity
    {
        $site = $this->em->find(self::ENTITY_CLASS, $id);

        if (!$site instanceof PublicationSiteEntity) {
            throw new RuntimeException('Publication site not found');
        }

        return $site;
    }

    public function first(): ?PublicationSiteEntity
    {
        $result = $this->query()
            ->orderBy(self::ALIAS . '.createdAt', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getResult();

        return $result[0] ?? null;
    }
}
