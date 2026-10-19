<?php

declare(strict_types=1);

namespace Ai\Domain\Entities;

use Ai\Domain\ValueObjects\GenerationFeedbackCategory;
use Ai\Domain\ValueObjects\GenerationFeedbackSentiment;
use Ai\Domain\ValueObjects\GenerationFeedbackStatus;
use Ai\Domain\ValueObjects\GenerationFeedbackSurface;
use Ai\Domain\ValueObjects\ItemType;
use Ai\Domain\ValueObjects\State;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'generation_feedback')]
#[ORM\UniqueConstraint(name: 'UNIQ_GENERATION_FEEDBACK_ITEM_USER', columns: ['library_item_id', 'user_id'])]
#[ORM\Index(columns: ['status', 'updated_at'], name: 'IDX_GENERATION_FEEDBACK_TRIAGE')]
#[ORM\Index(columns: ['workspace_id', 'created_at'], name: 'IDX_GENERATION_FEEDBACK_WORKSPACE')]
#[ORM\Index(columns: ['assignee_id', 'status'], name: 'IDX_GENERATION_FEEDBACK_ASSIGNEE')]
/**
 * The feedback aggregate deliberately keeps its immutable generation context
 * beside the triage fields so an administrator never has to inspect prompts.
 *
 * @SuppressWarnings(PHPMD.ExcessiveParameterList)
 * @SuppressWarnings(PHPMD.TooManyFields)
 */
final class GenerationFeedbackEntity
{
    public const MAX_COMMENT_LENGTH = 1000;

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $identifier;

    #[ORM\ManyToOne(targetEntity: AbstractLibraryItemEntity::class)]
    #[ORM\JoinColumn(name: 'library_item_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private AbstractLibraryItemEntity $libraryItem;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'assignee_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $assignee = null;

    #[ORM\Column(type: Types::STRING, length: 16, enumType: GenerationFeedbackSentiment::class)]
    private GenerationFeedbackSentiment $sentiment;

    #[ORM\Column(type: Types::STRING, length: 32, enumType: GenerationFeedbackCategory::class)]
    private GenerationFeedbackCategory $category;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $comment;

    #[ORM\Column(type: Types::STRING, length: 24, enumType: GenerationFeedbackSurface::class)]
    private GenerationFeedbackSurface $surface;

    #[ORM\Column(type: Types::STRING, length: 24, enumType: ItemType::class, name: 'result_type')]
    private ItemType $resultType;

    #[ORM\Column(type: Types::STRING, length: 32, name: 'ui_version')]
    private string $uiVersion;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $model;

    #[ORM\Column(type: Types::STRING, length: 64, nullable: true, name: 'error_code')]
    private ?string $errorCode;

    #[ORM\Column(type: Types::SMALLINT, enumType: State::class, name: 'result_state')]
    private State $resultState;

    #[ORM\Column(type: Types::STRING, length: 16, enumType: GenerationFeedbackStatus::class)]
    private GenerationFeedbackStatus $status;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'updated_at')]
    private DateTimeInterface $updatedAt;

    public function __construct(
        AbstractLibraryItemEntity $libraryItem,
        UserEntity $user,
        GenerationFeedbackSentiment $sentiment,
        GenerationFeedbackCategory $category,
        GenerationFeedbackSurface $surface,
        ItemType $resultType,
        string $uiVersion,
        ?string $model,
        ?string $errorCode,
        State $resultState,
        ?string $comment = null,
    ) {
        $this->identifier = new Id();
        $this->libraryItem = $libraryItem;
        $this->workspace = $libraryItem->getWorkspace();
        $this->user = $user;
        $this->sentiment = $sentiment;
        $this->category = $category;
        $this->surface = $surface;
        $this->resultType = $resultType;
        $this->uiVersion = self::cleanVersion($uiVersion);
        $this->model = self::cleanNullable($model, 255);
        $this->errorCode = self::cleanErrorCode($errorCode);
        $this->resultState = $resultState;
        $this->comment = self::cleanComment($comment);
        $this->status = GenerationFeedbackStatus::NEW;
        $this->createdAt = new DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function updateFromUser(
        GenerationFeedbackSentiment $sentiment,
        GenerationFeedbackCategory $category,
        GenerationFeedbackSurface $surface,
        State $resultState,
        ?string $errorCode,
        ?string $comment,
    ): self {
        $this->sentiment = $sentiment;
        $this->category = $category;
        $this->surface = $surface;
        $this->resultState = $resultState;
        $this->errorCode = self::cleanErrorCode($errorCode);
        $this->comment = self::cleanComment($comment);
        $this->status = GenerationFeedbackStatus::NEW;
        $this->updatedAt = new DateTimeImmutable();

        return $this;
    }

    public function triage(GenerationFeedbackStatus $status, ?UserEntity $assignee): self
    {
        $this->status = $status;
        $this->assignee = $assignee;
        $this->updatedAt = new DateTimeImmutable();

        return $this;
    }

    public function getId(): Id
    {
        return $this->identifier;
    }
    public function getLibraryItem(): AbstractLibraryItemEntity
    {
        return $this->libraryItem;
    }
    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }
    public function getUser(): UserEntity
    {
        return $this->user;
    }
    public function getAssignee(): ?UserEntity
    {
        return $this->assignee;
    }
    public function getSentiment(): GenerationFeedbackSentiment
    {
        return $this->sentiment;
    }
    public function getCategory(): GenerationFeedbackCategory
    {
        return $this->category;
    }
    public function getComment(): ?string
    {
        return $this->comment;
    }
    public function getSurface(): GenerationFeedbackSurface
    {
        return $this->surface;
    }
    public function getResultType(): ItemType
    {
        return $this->resultType;
    }
    public function getUiVersion(): string
    {
        return $this->uiVersion;
    }
    public function getModel(): ?string
    {
        return $this->model;
    }
    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }
    public function getResultState(): State
    {
        return $this->resultState;
    }
    public function getStatus(): GenerationFeedbackStatus
    {
        return $this->status;
    }
    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
    public function getUpdatedAt(): DateTimeInterface
    {
        return $this->updatedAt;
    }

    private static function cleanComment(?string $comment): ?string
    {
        $comment = trim((string) $comment);
        return $comment === '' ? null : mb_substr($comment, 0, self::MAX_COMMENT_LENGTH);
    }

    private static function cleanVersion(string $version): string
    {
        $version = trim($version);
        return mb_substr($version === '' ? 'dev' : $version, 0, 32);
    }

    private static function cleanNullable(?string $value, int $maxLength): ?string
    {
        $value = trim((string) $value);
        return $value === '' ? null : mb_substr($value, 0, $maxLength);
    }

    private static function cleanErrorCode(?string $errorCode): ?string
    {
        $errorCode = self::cleanNullable($errorCode, 64);
        if ($errorCode === null || !preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/i', $errorCode)) {
            return null;
        }

        return strtolower($errorCode);
    }
}
