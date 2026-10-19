<?php

declare(strict_types=1);

namespace Rag\Domain\Entities;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use DomainException;
use Rag\Domain\ValueObjects\RagUsageKind;
use Shared\Domain\ValueObjects\Id;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'rag_usage_metric')]
#[ORM\Index(name: 'IDX_RAG_USAGE_WORKSPACE_TIME', columns: ['workspace_id', 'recorded_at'])]
// Doctrine doit pouvoir generer un proxy lazy pour cette entite lorsqu'elle
// est atteinte depuis les relations du control plane RAG.
class RagUsageMetricEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)] private Id $id;
    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;
    #[ORM\ManyToOne(targetEntity: RagAssistantBindingEntity::class)]
    #[ORM\JoinColumn(name: 'assistant_id', nullable: false, onDelete: 'CASCADE')]
    private RagAssistantBindingEntity $assistant;
    #[ORM\ManyToOne(targetEntity: RagRemoteOperationEntity::class)]
    #[ORM\JoinColumn(name: 'operation_id', nullable: true, onDelete: 'SET NULL')]
    private ?RagRemoteOperationEntity $operation;
    #[ORM\Column(type: Types::STRING, enumType: RagUsageKind::class, length: 16)] private RagUsageKind $kind;
    #[ORM\Column(type: Types::INTEGER)] private int $quantity;
    #[ORM\Column(type: Types::STRING, length: 24)] private string $unit;
    #[ORM\Column(name: 'prompt_tokens', type: Types::INTEGER, nullable: true)] private ?int $promptTokens;
    #[ORM\Column(name: 'latency_ms', type: Types::INTEGER, nullable: true)] private ?int $latencyMs;
    #[ORM\Column(name: 'recorded_at', type: Types::DATETIME_IMMUTABLE)] private DateTimeImmutable $recordedAt;

    public function __construct(
        RagAssistantBindingEntity $assistant,
        RagUsageKind $kind,
        int $quantity,
        string $unit,
        ?int $promptTokens = null,
        ?int $latencyMs = null,
        ?RagRemoteOperationEntity $operation = null,
    ) {
        if (
            $quantity < 0 || $unit === '' || strlen($unit) > 24
            || ($promptTokens !== null && $promptTokens < 0)
            || ($latencyMs !== null && $latencyMs < 0)
            || ($operation !== null && !$operation->getWorkspace()->getId()->equals(
                $assistant->getWorkspace()->getId()
            ))
        ) {
            throw new DomainException('Invalid managed RAG usage metric.');
        }
        $this->id = new Id();
        $this->workspace = $assistant->getWorkspace();
        $this->assistant = $assistant;
        $this->operation = $operation;
        $this->kind = $kind;
        $this->quantity = $quantity;
        $this->unit = $unit;
        $this->promptTokens = $promptTokens;
        $this->latencyMs = $latencyMs;
        $this->recordedAt = new DateTimeImmutable();
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }
    public function getId(): Id
    {
        return $this->id;
    }
    public function getAssistant(): RagAssistantBindingEntity
    {
        return $this->assistant;
    }
    public function getOperation(): ?RagRemoteOperationEntity
    {
        return $this->operation;
    }
    public function getKind(): RagUsageKind
    {
        return $this->kind;
    }
    public function getQuantity(): int
    {
        return $this->quantity;
    }
    public function getUnit(): string
    {
        return $this->unit;
    }
    public function getPromptTokens(): ?int
    {
        return $this->promptTokens;
    }
    public function getLatencyMs(): ?int
    {
        return $this->latencyMs;
    }
    public function getRecordedAt(): DateTimeImmutable
    {
        return $this->recordedAt;
    }
}
