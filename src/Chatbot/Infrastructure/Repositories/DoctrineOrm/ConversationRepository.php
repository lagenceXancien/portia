<?php

declare(strict_types=1);

namespace Chatbot\Infrastructure\Repositories\DoctrineOrm;

use Chatbot\Domain\Entities\ChatbotEntity;
use Chatbot\Domain\Entities\ConversationEntity;
use Chatbot\Domain\Entities\ContactEntity;
use Chatbot\Domain\Exceptions\ConversationNotFoundException;
use Chatbot\Domain\Repositories\ConversationRepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use Chatbot\Domain\ValueObjects\SortParameter;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Iterator;
use Override;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use Workspace\Domain\Entities\WorkspaceEntity;

class ConversationRepository extends AbstractRepository implements ConversationRepositoryInterface
{
    private const ENTITY_CLASS = ConversationEntity::class;
    private const ALIAS = 'chatbot_conversation';
    private ?SortParameter $sortParameter = null;

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(ConversationEntity $conversation): static
    {
        $this->em->persist($conversation);
        return $this;
    }

    #[Override]
    public function remove(ConversationEntity $conversation): static
    {
        $this->em->remove($conversation);
        return $this;
    }

    #[Override]
    public function ofId(Id $id): ConversationEntity
    {
        $object = $this->em->find(self::ENTITY_CLASS, $id);

        if ($object instanceof ConversationEntity) {
            return $object;
        }

        throw new ConversationNotFoundException($id);
    }

    #[Override]
    public function filterByContact(Id|ContactEntity $contact): static
    {
        $id = $contact instanceof ContactEntity
            ? $contact->getId()
            : $contact;

        return $this->filter(static function (QueryBuilder $qb) use ($id) {
            $qb->andWhere(self::ALIAS . '.contact = :contact')
                ->setParameter(
                    ':contact',
                    $id->getValue()->getBytes(),
                    Types::STRING
                );
        });
    }

    #[Override]
    public function filterByChatbot(Id|ChatbotEntity $chatbot): static
    {
        $id = $chatbot instanceof ChatbotEntity
            ? $chatbot->getId()
            : $chatbot;

        return $this->filter(static function (QueryBuilder $qb) use ($id) {
            $qb->andWhere(self::ALIAS . '.chatbot = :chatbot')
                ->setParameter(
                    ':chatbot',
                    $id->getValue()->getBytes(),
                    Types::STRING
                );
        });
    }

    #[Override]
    public function filterByWorkspace(Id|WorkspaceEntity $workspace): static
    {
        $id = $workspace instanceof WorkspaceEntity
            ? $workspace->getId()
            : $workspace;

        return $this->filter(static function (QueryBuilder $qb) use ($id) {
            $qb->andWhere(self::ALIAS . '.workspace = :workspace')
                ->setParameter(
                    ':workspace',
                    $id->getValue()->getBytes(),
                    Types::STRING
                );
        });
    }

    #[Override]
    public function search(string $query): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($query) {
            $qb->andWhere(self::ALIAS . '.title.value LIKE :query')
                ->setParameter(':query', '%' . $query . '%', Types::STRING);
        });
    }

    #[Override]
    public function sort(
        SortDirection $direction,
        ?SortParameter $parameter = null
    ): static {
        $cloned = $this->doSort($direction, $this->getSortKey($parameter));
        $cloned->sortParameter = $parameter;
        return $cloned;
    }

    #[Override]
    public function startingAfter(ConversationEntity $cursor): Iterator
    {
        return $this->doStartingAfter(
            $cursor->getId(),
            $this->getCompareValue($cursor)
        );
    }

    #[Override]
    public function endingBefore(ConversationEntity $cursor): Iterator
    {
        return $this->doEndingBefore(
            $cursor->getId(),
            $this->getCompareValue($cursor)
        );
    }

    /**
     * Returns the sort key based on the given SortParameter.
     *
     * @param SortParameter $param The sort parameter.
     * @return null|string The sort key or null if the sort parameter is not 
     * recognized.
     */
    private function getSortKey(
        ?SortParameter $param
    ): ?string {
        return match ($param) {
            SortParameter::ID => 'id.value',
            SortParameter::CREATED_AT => 'createdAt',
            SortParameter::UPDATED_AT => 'updatedAt',
            SortParameter::TITLE => 'title.value',
            default => null
        };
    }

    /**
     * Returns the compare value based on the current sort parameter 
     * and the given ConversationEntity.
     *
     * @param ConversationEntity $cursor The conversation entity to compare.
     * @return null|string|DateTimeInterface The compare value or null if the 
     * sort parameter is not recognized.
     */
    private function getCompareValue(
        ConversationEntity $cursor
    ): null|string|DateTimeInterface {
        return match ($this->sortParameter) {
            SortParameter::ID => $cursor->getId()->getValue()->getBytes(),
            SortParameter::CREATED_AT => $cursor->getCreatedAt(),
            SortParameter::UPDATED_AT => $cursor->getUpdatedAt(),
            SortParameter::TITLE => $cursor->getTitle()->value,
            default => null
        };
    }
}
