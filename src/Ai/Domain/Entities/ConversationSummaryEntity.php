<?php

declare(strict_types=1);

namespace Ai\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Ramsey\Uuid\UuidInterface;

/**
 * Episodic summary and consolidation watermark for a permanent conversation.
 *
 * Powers `chat_history` v2 relevance search across months of discussions and
 * ensures asynchronous consolidation never re-processes unchanged threads.
 */
#[ORM\Entity]
#[ORM\Table(name: 'conversation_summary')]
#[ORM\Index(columns: ['workspace_id', 'user_id', 'updated_at'], name: 'IDX_CONV_SUMMARY_SCOPE')]
class ConversationSummaryEntity
{
    #[ORM\Id]
    #[ORM\Column(name: 'conversation_id', type: 'uuid_binary')]
    private UuidInterface $conversationId;

    #[ORM\Column(name: 'workspace_id', type: 'uuid_binary')]
    private UuidInterface $workspaceId;

    #[ORM\Column(name: 'user_id', type: 'uuid_binary')]
    private UuidInterface $userId;

    #[ORM\Column(name: 'last_message_id', type: 'uuid_binary')]
    private UuidInterface $lastMessageId;

    #[ORM\Column(name: 'summary_text', type: Types::TEXT)]
    private string $summaryText;

    #[ORM\Column(name: 'keywords', type: Types::TEXT, nullable: true)]
    private ?string $keywords = null;

    #[ORM\Column(name: 'memory_consolidated_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $memoryConsolidatedAt = null;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $updatedAt;

    public function __construct(
        ConversationEntity $conversation,
        UuidInterface $lastMessageId,
        string $summaryText,
        ?string $keywords = null,
    ) {
        $this->conversationId = $conversation->getId()->getValue();
        $this->workspaceId = $conversation->getWorkspace()->getId()->getValue();
        $this->userId = $conversation->getUser()->getId()->getValue();
        $this->lastMessageId = $lastMessageId;
        $this->summaryText = trim($summaryText);
        $this->keywords = $keywords !== null && trim($keywords) !== '' ? trim($keywords) : null;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function getConversationId(): UuidInterface
    {
        return $this->conversationId;
    }

    public function getWorkspaceId(): UuidInterface
    {
        return $this->workspaceId;
    }

    public function getUserId(): UuidInterface
    {
        return $this->userId;
    }

    public function getLastMessageId(): UuidInterface
    {
        return $this->lastMessageId;
    }

    public function getSummaryText(): string
    {
        return $this->summaryText;
    }

    public function getKeywords(): ?string
    {
        return $this->keywords;
    }

    public function getMemoryConsolidatedAt(): ?DateTimeInterface
    {
        return $this->memoryConsolidatedAt;
    }

    public function getUpdatedAt(): DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function refresh(
        UuidInterface $lastMessageId,
        string $summaryText,
        ?string $keywords = null,
    ): self {
        $this->lastMessageId = $lastMessageId;
        $this->summaryText = trim($summaryText);
        $this->keywords = $keywords !== null && trim($keywords) !== '' ? trim($keywords) : null;
        $this->updatedAt = new DateTimeImmutable();

        return $this;
    }

    public function markMemoryConsolidated(): self
    {
        $this->memoryConsolidatedAt = new DateTimeImmutable();

        return $this;
    }
}
