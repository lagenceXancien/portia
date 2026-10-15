<?php

declare(strict_types=1);

namespace Rag\Domain\Entities;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use DomainException;
use Rag\Domain\ValueObjects\RagAssistantStatus;
use Shared\Domain\ValueObjects\Id;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'rag_assistant_binding')]
#[ORM\UniqueConstraint(name: 'UNIQ_RAG_ASSISTANT_WORKSPACE', columns: ['workspace_id'])]
#[ORM\UniqueConstraint(name: 'UNIQ_RAG_ASSISTANT_REMOTE', columns: ['assistant_name'])]
// Doctrine doit pouvoir generer un proxy lazy pour cette entite lorsqu'elle
// est atteinte depuis un document ou une operation RAG. Les entites ORM
// relationnelles ne doivent donc pas etre finalisees.
class RagAssistantBindingEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)] private Id $id;
    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;
    #[ORM\ManyToOne(targetEntity: RagWorkspaceConnectionEntity::class)]
    #[ORM\JoinColumn(name: 'connection_id', nullable: false, onDelete: 'CASCADE')]
    private RagWorkspaceConnectionEntity $connection;
    #[ORM\Column(name: 'assistant_name', type: Types::STRING, length: 63)] private string $assistantName;
    #[ORM\Column(name: 'data_host', type: Types::STRING, length: 255)] private string $dataHost;
    #[ORM\Column(type: Types::STRING, length: 8)] private string $region;
    #[ORM\Column(type: Types::STRING, enumType: RagAssistantStatus::class, length: 16)]
    private RagAssistantStatus $status = RagAssistantStatus::INITIALIZING;
    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)] private DateTimeImmutable $createdAt;
    #[ORM\Column(name: 'synced_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $syncedAt = null;
    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)] private DateTimeImmutable $updatedAt;

    public function __construct(RagWorkspaceConnectionEntity $connection, string $assistantName, string $dataHost)
    {
        if (
            preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $assistantName) !== 1
            || filter_var($dataHost, FILTER_VALIDATE_URL) === false
            || parse_url($dataHost, PHP_URL_SCHEME) !== 'https'
        ) {
            throw new DomainException('Invalid managed RAG assistant reference.');
        }
        $this->id = new Id();
        $this->workspace = $connection->getWorkspace();
        $this->connection = $connection;
        $this->assistantName = $assistantName;
        $this->dataHost = rtrim($dataHost, '/');
        $this->region = $connection->getRegion();
        $this->createdAt = new DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): Id
    {
        return $this->id;
    }
    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }
    public function getConnection(): RagWorkspaceConnectionEntity
    {
        return $this->connection;
    }
    public function getAssistantName(): string
    {
        return $this->assistantName;
    }
    public function getDataHost(): string
    {
        return $this->dataHost;
    }
    public function getRegion(): string
    {
        return $this->region;
    }
    public function getStatus(): RagAssistantStatus
    {
        return $this->status;
    }
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function markReady(): void
    {
        $this->status = RagAssistantStatus::READY;
        $this->syncedAt = new DateTimeImmutable();
        $this->updatedAt = $this->syncedAt;
    }

    public function markDegraded(): void
    {
        $this->status = RagAssistantStatus::DEGRADED;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function markDeleting(): void
    {
        $this->status = RagAssistantStatus::DELETING;
        $this->updatedAt = new DateTimeImmutable();
    }
}
