<?php

declare(strict_types=1);

namespace ClientPresentation\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\ParameterType;
use ClientPresentation\Domain\Entities\ClientPresentationCommentEntity;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use ClientPresentation\Domain\Exceptions\ClientPresentationCommentNotFoundException;
use ClientPresentation\Domain\Repositories\ClientPresentationCommentRepositoryInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Override;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;

class ClientPresentationCommentRepository extends AbstractRepository implements ClientPresentationCommentRepositoryInterface
{
    private const ENTITY_CLASS = ClientPresentationCommentEntity::class;
    private const ALIAS = 'comment';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(ClientPresentationCommentEntity $comment): static
    {
        $this->em->persist($comment);
        return $this;
    }

    #[Override]
    public function remove(ClientPresentationCommentEntity $comment): static
    {
        $this->em->remove($comment);
        return $this;
    }

    #[Override]
    public function ofId(Id $id): ClientPresentationCommentEntity
    {
        $object = $this->em->find(self::ENTITY_CLASS, $id);
        if ($object instanceof ClientPresentationCommentEntity) {
            return $object;
        }

        throw new ClientPresentationCommentNotFoundException($id);
    }

    #[Override]
    public function filterByPresentation(ClientPresentationEntity $presentation): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($presentation) {
            $qb->andWhere(self::ALIAS . '.presentation = :presentation')
                ->setParameter(':presentation', $presentation->getId()->getValue()->getBytes(), ParameterType::BINARY);
        });
    }

    #[Override]
    public function filterByStatus(string $status): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($status) {
            $qb->andWhere(self::ALIAS . '.status = :status')
                ->setParameter(':status', $status, Types::STRING);
        });
    }

    #[Override]
    public function sortByCreated(SortDirection $dir): static
    {
        return $this->doSort($dir, 'createdAt');
    }
}
