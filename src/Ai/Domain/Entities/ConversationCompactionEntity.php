<?php

declare(strict_types=1);

namespace Ai\Domain\Entities;

use Ai\Application\Services\Context\CompactionSnapshot;
use Ai\Domain\ValueObjects\Model;
use Billing\Domain\ValueObjects\CreditCount;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;

/**
 * Persistent, branch-aware compaction checkpoint for long conversations.
 *
 * Anchored on `upToMessage` so regenerating or branching earlier in the tree
 * never inherits a summary written on a sibling branch. Recursive compaction
 * chains through `previousCompaction`.
 */
#[ORM\Entity]
#[ORM\Table(name: 'conversation_compaction')]
#[ORM\Index(columns: ['conversation_id', 'up_to_message_id', 'created_at'], name: 'IDX_CONV_COMPACTION_LOOKUP')]
#[ORM\Index(columns: ['previous_compaction_id'], name: 'IDX_CONV_COMPACTION_PREV')]
class ConversationCompactionEntity
{
    public const TRIGGER_AUTO = 'auto';
    public const TRIGGER_MANUAL = 'manual';

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: ConversationEntity::class, inversedBy: 'compactions')]
    #[ORM\JoinColumn(name: 'conversation_id', nullable: false, onDelete: 'CASCADE')]
    private ConversationEntity $conversation;

    #[ORM\ManyToOne(targetEntity: MessageEntity::class)]
    #[ORM\JoinColumn(name: 'up_to_message_id', nullable: false, onDelete: 'CASCADE')]
    private MessageEntity $upToMessage;

    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'previous_compaction_id', nullable: true, onDelete: 'SET NULL')]
    private ?self $previousCompaction = null;

    #[ORM\Column(type: Types::STRING, name: 'trigger_type', length: 16)]
    private string $triggerType;

    #[ORM\Embedded(class: Model::class, columnPrefix: false)]
    private Model $model;

    #[ORM\Column(type: Types::TEXT, name: 'summary_text')]
    private string $summaryText;

    #[ORM\Column(type: Types::INTEGER, name: 'summary_tokens')]
    private int $summaryTokens;

    #[ORM\Column(type: Types::INTEGER, name: 'compacted_message_count')]
    private int $compactedMessageCount;

    #[ORM\Embedded(class: CreditCount::class, columnPrefix: 'used_credit_')]
    private CreditCount $cost;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    public function __construct(
        ConversationEntity $conversation,
        MessageEntity $upToMessage,
        string $summaryText,
        int $summaryTokens,
        int $compactedMessageCount,
        Model $model,
        string $triggerType = self::TRIGGER_AUTO,
        ?CreditCount $cost = null,
        ?self $previousCompaction = null,
    ) {
        $this->id = new Id();
        $this->conversation = $conversation;
        $this->upToMessage = $upToMessage;
        $this->previousCompaction = $previousCompaction;
        $this->triggerType = $triggerType === self::TRIGGER_MANUAL
            ? self::TRIGGER_MANUAL
            : self::TRIGGER_AUTO;
        $this->model = $model;
        $this->summaryText = trim($summaryText);
        $this->summaryTokens = max(1, $summaryTokens);
        $this->compactedMessageCount = max(1, $compactedMessageCount);
        $this->cost = $cost ?? new CreditCount(0);
        $this->createdAt = new DateTimeImmutable();

        $conversation->addCompaction($this);
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getConversation(): ConversationEntity
    {
        return $this->conversation;
    }

    public function getUpToMessage(): MessageEntity
    {
        return $this->upToMessage;
    }

    public function getPreviousCompaction(): ?self
    {
        return $this->previousCompaction;
    }

    public function getTriggerType(): string
    {
        return $this->triggerType;
    }

    public function getModel(): Model
    {
        return $this->model;
    }

    public function getSummaryText(): string
    {
        return $this->summaryText;
    }

    public function getSummaryTokens(): int
    {
        return $this->summaryTokens;
    }

    public function getCompactedMessageCount(): int
    {
        return $this->compactedMessageCount;
    }

    public function getCost(): CreditCount
    {
        return $this->cost;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function toSnapshot(): CompactionSnapshot
    {
        return new CompactionSnapshot(
            id: (string) $this->id->getValue(),
            upToMessageId: (string) $this->upToMessage->getId()->getValue(),
            summaryText: $this->summaryText,
            summaryTokens: $this->summaryTokens,
            compactedMessageCount: $this->compactedMessageCount,
        );
    }
}
