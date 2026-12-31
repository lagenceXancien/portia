<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Repositories\DoctrineOrm;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ArtifactEntity;
use Ai\Domain\Entities\ClassificationEntity;
use Ai\Domain\Entities\CompositionEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\IsolatedVoiceEntity;
use Ai\Domain\Entities\MemoryEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Entities\SpeechEntity;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Entities\LibraryItemFavoriteEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\ExternalId;
use Ai\Domain\ValueObjects\ItemType;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\PrivateSessionId;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use Ai\Domain\ValueObjects\SortParameter;
use Ai\Domain\ValueObjects\State;
use Ai\Domain\ValueObjects\Visibility;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\NoResultException;
use Doctrine\ORM\QueryBuilder;
use DomainException;
use InvalidArgumentException;
use Iterator;
use Override;
use RuntimeException;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** @SuppressWarnings(PHPMD.ExcessiveClassComplexity) one short filter per question asked of the library */
class LibraryItemRepository extends AbstractRepository implements
    LibraryItemRepositoryInterface
{
    private const ENTITY_CLASS = AbstractLibraryItemEntity::class;
    private const ALIAS = 'library_item';

    private ?SortParameter $sortParameter = null;

    /**
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(
        AbstractLibraryItemEntity $item
    ): LibraryItemRepositoryInterface {
        $this->em->persist($item);
        return $this;
    }

    #[Override]
    public function remove(
        AbstractLibraryItemEntity $item
    ): LibraryItemRepositoryInterface {
        $this->em->remove($item);
        return $this;
    }

    #[Override]
    public function ofId(Id $id): AbstractLibraryItemEntity
    {
        $object = $this->em->find(self::ENTITY_CLASS, $id);

        if ($object instanceof AbstractLibraryItemEntity) {
            if ($object instanceof DocumentEntity) {
                $this->em->refresh($object);
            }

            return $object;
        }

        throw new LibraryItemNotFoundException($id);
    }

    #[Override]
    public function ofExternalId(
        ExternalId $externalId
    ): AbstractLibraryItemEntity {
        try {
            // andWhere: a filter set before (workspace, type) keeps its clause
            // and its bound parameter; "where" would drop the clause only.
            $object = $this->query()
                ->andWhere(self::ALIAS . '.externalId.value = :externalId')
                ->setParameter(':externalId', $externalId->value)
                ->getQuery()
                ->getSingleResult();
        } catch (NoResultException) {
            throw new LibraryItemNotFoundException($externalId);
        } catch (NonUniqueResultException) {
            throw new DomainException('More than one result found');
        }

        return $object;
    }

    #[Override]
    public function filterByUser(
        Id|UserEntity $user,
        Visibility|Id|WorkspaceEntity $visibility = Visibility::PRIVATE
    ): static {
        $id = $user instanceof UserEntity
            ? $user->getId()
            : $user;

        return $this->filter(static function (
            QueryBuilder $qb
        ) use (
            $id,
            $visibility
) {
            if (
                $visibility instanceof WorkspaceEntity
                || $visibility instanceof Id
            ) {
                $wsid = $visibility instanceof WorkspaceEntity
                    ? $visibility->getId()
                    : $visibility;

                $qb->andWhere(
                    $qb->expr()
                        ->orX(
                            self::ALIAS . '.user = :user',
                            $qb->expr()->andX(
                                self::ALIAS . '.visibility = :visibility',
                                self::ALIAS . '.workspace = :workspace'
                            )
                        )
                )
                    ->setParameter(
                        ':user',
                        $id->getValue()->getBytes(),
                        Types::BINARY
                    )
                    ->setParameter(
                        ':visibility',
                        Visibility::WORKSPACE->value,
                        Types::SMALLINT
                    )
                    ->setParameter(
                        ':workspace',
                        $wsid->getValue()->getBytes(),
                        Types::BINARY
                    );

                return;
            }

            $qb->andWhere(self::ALIAS . '.user = :user')
                ->setParameter(
                    ':user',
                    $id->getValue()->getBytes(),
                    Types::BINARY
                );
        });
    }

    #[Override]
    /**
     * Les crÃ©ations publiÃ©es, tous espaces confondus : la page Explorer.
     * MÃªme rÃ¨gle que les assistants publics.
     */
    public function filterPublic(): static
    {
        return $this->filter(static function (QueryBuilder $qb) {
            $qb->andWhere(self::ALIAS . '.visibility = :public_visibility')
                ->andWhere(self::ALIAS . '.workspace IS NOT NULL')
                ->andWhere(self::ALIAS . '.user IS NOT NULL')
                ->setParameter(':public_visibility', Visibility::PUBLIC->value, Types::STRING);
        });
    }

    #[Override]
    public function filterByCommunity(): static
    {
        return $this->filter(static function (QueryBuilder $qb) {
            $qb->andWhere(self::ALIAS . '.isCommunity = :isCommunity')
                ->setParameter(':isCommunity', true, Types::BOOLEAN);
        });
    }

    #[Override]
    public function filterByPinned(): static
    {
        return $this->filter(static function (QueryBuilder $qb) {
            $qb->andWhere(self::ALIAS . '.isPinned = :isPinned')
                ->setParameter(':isPinned', true, Types::BOOLEAN);
        });
    }

    #[Override]
    public function filterByFavoriteOf(Id|UserEntity $user, Id|WorkspaceEntity $workspace): static
    {
        $userId = $user instanceof UserEntity ? $user->getId() : $user;
        $workspaceId = $workspace instanceof WorkspaceEntity ? $workspace->getId() : $workspace;

        return $this->filter(static function (QueryBuilder $qb) use ($userId, $workspaceId) {
            $qb->andWhere(
                'EXISTS (SELECT 1 FROM ' . LibraryItemFavoriteEntity::class . ' favorite'
                . ' WHERE favorite.libraryItem = ' . self::ALIAS
                . ' AND favorite.user = :favoriteUser AND favorite.workspace = :favoriteWorkspace)'
            )
                ->setParameter(':favoriteUser', $userId->getValue()->getBytes(), Types::BINARY)
                ->setParameter(':favoriteWorkspace', $workspaceId->getValue()->getBytes(), Types::BINARY);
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
                    Types::BINARY
                );
        });
    }

    #[Override]
    public function filterById(Id|array $ids): static
    {
        $ids = $ids instanceof Id ? [$ids] : $ids;
        return $this->filter(static function (QueryBuilder $qb) use ($ids) {
            if ($ids === []) {
                $qb->andWhere('1 = 0');
                return;
            }
            $qb->andWhere(self::ALIAS . '.id.value IN (:accessIds)')
                ->setParameter(
                    'accessIds',
                    array_map(static fn(Id $id): string => $id->getValue()->getBytes(), $ids),
                    \Doctrine\DBAL\ArrayParameterType::BINARY,
                );
        });
    }

    #[Override]
    public function filterByState(State ...$states): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($states) {
            $values = array_map(fn(State $state) => $state->value, $states);

            $qb->andWhere(self::ALIAS . '.state IN (:states)')
                ->setParameter(':states', $values, Types::SIMPLE_ARRAY);
        });
    }

    #[Override]
    public function filterByType(ItemType $type): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($type) {
            match ($type) {
                ItemType::DOCUMENT => $qb->resetDQLPart('from')
                    ->from(DocumentEntity::class, self::ALIAS),

                ItemType::IMAGE => $qb->resetDQLPart('from')
                    ->from(ImageEntity::class, self::ALIAS),

                ItemType::VIDEO => $qb->resetDQLPart('from')
                    ->from(VideoEntity::class, self::ALIAS),

                ItemType::TRANSCRIPTION => $qb->resetDQLPart('from')
                    ->from(TranscriptionEntity::class, self::ALIAS),

                ItemType::SPEECH => $qb->resetDQLPart('from')
                    ->from(SpeechEntity::class, self::ALIAS),

                ItemType::CONVERSATION => $qb->resetDQLPart('from')
                    ->from(ConversationEntity::class, self::ALIAS),

                ItemType::ISOLATED_VOICE => $qb->resetDQLPart('from')
                    ->from(IsolatedVoiceEntity::class, self::ALIAS),

                ItemType::CLASSIFICATION => $qb->resetDQLPart('from')
                    ->from(ClassificationEntity::class, self::ALIAS),

                ItemType::COMPOSITION => $qb->resetDQLPart('from')
                    ->from(CompositionEntity::class, self::ALIAS),

                ItemType::MEMORY => $qb->resetDQLPart('from')
                    ->from(MemoryEntity::class, self::ALIAS),

                ItemType::ARTIFACT => $qb->resetDQLPart('from')
                    ->from(ArtifactEntity::class, self::ALIAS),

                default => null,
            };
        });
    }

    #[Override]
    public function filterByModel(Model $model): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($model) {
            $qb->andWhere(self::ALIAS . '.model.value = :model')
                ->setParameter(
                    ':model',
                    $model->value,
                    Types::STRING
                );
        });
    }

    /**
     * The items in the trash only (e22). The base query leaves them out, so its
     * conditions are set again: to be asked before any other filter.
     */
    #[Override]
    public function filterTrashed(): static
    {
        return $this->filter(static function (QueryBuilder $qb) {
            $qb->resetDQLPart('where')
                ->andWhere(self::ALIAS . '.deletedAt IS NOT NULL');
        });
    }

    #[Override]
    public function excludeMetaKey(string $key): static
    {
        $needle = sprintf('"%s"', addcslashes($key, '"\\'));
        // One parameter per key: a shared name kept only the last key excluded.
        $parameter = 'excludedMetaKey' . substr(md5($key), 0, 8);

        return $this->filter(static function (QueryBuilder $qb) use ($needle, $parameter) {
            $qb->andWhere(
                $qb->expr()->orX(
                    self::ALIAS . '.meta.data IS NULL',
                    self::ALIAS . '.meta.data NOT LIKE :' . $parameter
                )
            )->setParameter(':' . $parameter, '%' . $needle . '%', Types::STRING);
        });
    }

    #[Override]
    public function withMetaKey(string $key): static
    {
        // The same LIKE scan as excludeMetaKey; the colon keeps "montage" from matching "montages". The underscore is
        // not escaped: SQLite knows no escape character unless told, and found nothing (25/12).
        $needle = sprintf('"%s":', addcslashes($key, '"\\'));

        return $this->filter(static function (QueryBuilder $qb) use ($needle) {
            $qb->andWhere(self::ALIAS . '.meta.data LIKE :withMetaKey')
                ->setParameter(':withMetaKey', '%' . $needle . '%', Types::STRING);
        });
    }

    #[Override]
    public function filterByMetaValue(string $key, string $value): static
    {
        // Meta is a JSON blob, so this is the same LIKE scan excludeMetaKey
        // already relies on — narrow enough because every caller also filters
        // by user, workspace and type first.
        $needle = sprintf(
            '"%s":"%s"',
            addcslashes($key, '"\\'),
            addcslashes($value, '"\\')
        );

        // One parameter per key, as above: with a shared name, the last filter replaced the others.
        $parameter = 'metaValue' . substr(md5($key), 0, 8);

        return $this->filter(static function (QueryBuilder $qb) use ($needle, $parameter) {
            $qb->andWhere(self::ALIAS . '.meta.data LIKE :' . $parameter)
                ->setParameter(':' . $parameter, '%' . $needle . '%', Types::STRING);
        });
    }

    #[Override]
    public function filterByRequestParam(string $key, string $value): static
    {
        // MySQL and SQLite do not write the JSON alike (spaces, escapes): the
        // value alone narrows the rows, the caller checks the key on the entity.
        // A % or _ in the value only widens the match.
        return $this->filter(static function (QueryBuilder $qb) use ($value) {
            $qb->andWhere(self::ALIAS . '.requestParams LIKE :requestParam')
                ->setParameter(':requestParam', '%' . $value . '%', Types::STRING);
        });
    }

    #[Override]
    public function createdAfter(DateTimeInterface $date): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($date) {
            $qb->andWhere(self::ALIAS . '.createdAt >= :date')
                ->setParameter(':date', DateTime::createFromInterface($date), Types::DATETIME_MUTABLE);
        });
    }

    #[Override]
    public function createdBefore(DateTimeInterface $date): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($date) {
            $qb->andWhere(self::ALIAS . '.createdAt <= :date')
                ->setParameter(':date', DateTime::createFromInterface($date), Types::DATETIME_MUTABLE);
        });
    }

    #[Override]
    public function search(string $terms): static
    {
        // A media's prompt as its JSON request stores it: accents as é, slashes as \/.
        $prompt = addcslashes(substr((string) json_encode($terms), 1, -1), '\\');

        return $this->filter(
            static function (QueryBuilder $qb) use ($terms, $prompt) {
                // The title, a document's text (e22), what was said in a conversation or a media's prompt. A document's
                // content is a subclass field: asked through its own entity.
                // ponytail: LIKE scans, no full-text index; add one when a Library outgrows it. An Agent's own answers
                // are not messages: a conversation is found by the rest of what was said in it.
                $said = 'SELECT said.id.value FROM ' . MessageEntity::class . ' said'
                    . ' WHERE IDENTITY(said.conversation) = ' . self::ALIAS . '.id.value'
                    . ' AND said.content.value LIKE :search';
                $qb->andWhere(
                    $qb->expr()->orX(
                        self::ALIAS . '.title.value LIKE :search',
                        self::ALIAS . '.id.value IN (SELECT searched.id.value FROM ' . DocumentEntity::class . ' searched WHERE searched.content.value LIKE :search)',
                        'EXISTS (' . $said . ')',
                        self::ALIAS . '.requestParams LIKE :prompt'
                    )
                )
                    ->setParameter('search', '%' . $terms . '%')
                    ->setParameter('prompt', '%' . $prompt . '%');
            }
        );
    }

    #[Override]
    public function searchMemoryContent(string $terms): static
    {
        return $this->filter(
            static function (QueryBuilder $qb) use ($terms) {
                // Meme idiome que filterByType() : on repointe le FROM sur la
                // sous-classe, faute de quoi `content` n'existe pas en DQL.
                $qb->resetDQLPart('from')
                    ->from(MemoryEntity::class, self::ALIAS);

                $qb->andWhere(
                    $qb->expr()->orX(
                        self::ALIAS . '.title.value LIKE :search',
                        self::ALIAS . '.content.value LIKE :search'
                    )
                )->setParameter('search', '%' . $terms . '%');
            }
        );
    }

    #[Override]
    public function filterByMemoryHash(string $hash): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($hash) {
            $qb->resetDQLPart('from')
                ->from(MemoryEntity::class, self::ALIAS);

            $qb->andWhere(self::ALIAS . '.memoryHash = :memoryHash')
                ->setParameter(':memoryHash', $hash, Types::STRING);
        });
    }

    #[Override]
    public function onlyCreations(): static
    {
        return $this->filter(static function (QueryBuilder $qb) {
            // After filterByType() the query reads one kind only: keep the part that concerns it.
            $root = $qb->getRootEntities()[0] ?? self::ENTITY_CLASS;
            $spoken = sprintf(
                'EXISTS (SELECT creation_message.id.value FROM %s creation_message WHERE creation_message.conversation = %s)',
                MessageEntity::class,
                self::ALIAS,
            );
            if ($root === MemoryEntity::class) {
                $qb->andWhere('1 = 0');
            } elseif ($root === ConversationEntity::class) {
                $qb->andWhere($spoken);
            } elseif (is_a(ConversationEntity::class, $root, true)) {
                $qb->andWhere(self::ALIAS . ' NOT INSTANCE OF ' . MemoryEntity::class)
                    ->andWhere(self::ALIAS . ' NOT INSTANCE OF ' . ConversationEntity::class . ' OR ' . $spoken);
            }
        });
    }

    #[Override]
    public function excludeTemporary(): static
    {
        return $this->filter(static function (QueryBuilder $qb) {
            $qb->andWhere(self::ALIAS . '.expiresAt IS NULL');
        });
    }

    #[Override]
    public function filterByPrivateSession(PrivateSessionId $session): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($session) {
            if ($session->value === null) {
                // No session yet: nothing can belong to it.
                $qb->andWhere('1 = 0');
                return;
            }

            $qb->andWhere(self::ALIAS . '.privateSession.value = :privateSession')
                ->setParameter(
                    ':privateSession',
                    $session->value->getBytes(),
                    Types::STRING
                );
        });
    }

    #[Override]
    public function sort(
        SortDirection $dir,
        ?SortParameter $sortParameter = null
    ): static {
        $cloned = $this->doSort($dir, $this->getSortKey($sortParameter));
        $cloned->sortParameter = $sortParameter;

        return $cloned;
    }

    #[Override]
    public function startingAfter(
        AbstractLibraryItemEntity $cursor
    ): Iterator {
        return $this->doStartingAfter(
            $cursor->getId(),
            $this->getCompareValue($cursor)
        );
    }

    #[Override]
    public function endingBefore(
        AbstractLibraryItemEntity $cursor
    ): Iterator {
        return $this->doEndingBefore(
            $cursor->getId(),
            $this->getCompareValue($cursor)
        );
    }

    private function getSortKey(?SortParameter $param): ?string
    {
        return match ($param) {
            SortParameter::ID => 'id.value',
            SortParameter::CREATED_AT => 'createdAt',
            SortParameter::UPDATED_AT => 'updatedAt',
            SortParameter::TITLE => 'title.value',
            SortParameter::COMMUNITY_SHARED_AT => 'communitySharedAt',
            default => null,
        };
    }

    /**
     * @template T of AbstractLibraryItemEntity
     *
     * @param T $cursor
     * @return null|string|DateTimeInterface
     */
    private function getCompareValue(
        AbstractLibraryItemEntity $cursor
    ): null|string|DateTimeInterface {
        return match ($this->sortParameter) {
            SortParameter::ID => $cursor->getId()->getValue()->getBytes(),
            SortParameter::CREATED_AT => $cursor->getCreatedAt(),
            SortParameter::UPDATED_AT => $cursor->getUpdatedAt(),
            SortParameter::TITLE => method_exists($cursor, 'getTitle') ? $cursor->getTitle()->value : null,
            SortParameter::COMMUNITY_SHARED_AT => $cursor->getCommunitySharedAt(),
            default => null
        };
    }
}
