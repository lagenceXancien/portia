<?php

declare(strict_types=1);

namespace Rag\Domain\Entities;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use DomainException;
use Rag\Domain\ValueObjects\RagCircuitState;
use Rag\Domain\ValueObjects\RagConnectionStatus;
use Rag\Domain\ValueObjects\RagProvider;
use Shared\Domain\ValueObjects\Id;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'rag_workspace_connection')]
#[ORM\UniqueConstraint(name: 'UNIQ_RAG_CONNECTION_PROVIDER', columns: ['workspace_id', 'provider'])]
// Doctrine doit pouvoir generer un proxy lazy pour cette entite lorsqu'elle
// est atteinte depuis un Assistant RAG. Les entites ORM relationnelles ne
// doivent donc pas etre finalisees.
class RagWorkspaceConnectionEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)] private Id $id;
    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;
    #[ORM\Column(type: Types::STRING, enumType: RagProvider::class, length: 24)]
    private RagProvider $provider;
    #[ORM\Column(type: Types::STRING, length: 8)] private string $region;
    #[ORM\Column(type: Types::STRING, enumType: RagConnectionStatus::class, length: 16)]
    private RagConnectionStatus $status = RagConnectionStatus::DISABLED;
    #[ORM\Column(type: Types::BOOLEAN)] private bool $enabled = false;
    /** @var array<string, bool> */
    #[ORM\Column(name: 'feature_flags', type: Types::JSON)] private array $featureFlags = [];
    #[ORM\Column(name: 'circuit_state', type: Types::STRING, enumType: RagCircuitState::class, length: 16)]
    private RagCircuitState $circuitState = RagCircuitState::CLOSED;
    #[ORM\Column(name: 'circuit_failures', type: Types::INTEGER)] private int $circuitFailures = 0;
    #[ORM\Column(name: 'circuit_opened_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $circuitOpenedAt = null;
    #[ORM\Column(name: 'error_code', type: Types::STRING, length: 64, nullable: true)]
    private ?string $errorCode = null;
    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)] private DateTimeImmutable $createdAt;
    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)] private DateTimeImmutable $updatedAt;

    /** @param array<string, bool> $featureFlags */
    public function __construct(
        WorkspaceEntity $workspace,
        RagProvider $provider = RagProvider::PINECONE,
        string $region = 'eu',
        array $featureFlags = [],
    ) {
        if (!in_array($region, ['eu', 'us'], true) || array_filter($featureFlags, 'is_bool') !== $featureFlags) {
            throw new DomainException('Invalid managed RAG connection configuration.');
        }
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->provider = $provider;
        $this->region = $region;
        $this->featureFlags = $featureFlags;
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
    public function getProvider(): RagProvider
    {
        return $this->provider;
    }
    public function getRegion(): string
    {
        return $this->region;
    }
    public function getStatus(): RagConnectionStatus
    {
        return $this->status;
    }
    public function isEnabled(): bool
    {
        return $this->enabled;
    }
    /** @return array<string, bool> */
    public function getFeatureFlags(): array
    {
        return $this->featureFlags;
    }
    public function getCircuitState(): RagCircuitState
    {
        return $this->circuitState;
    }
    public function getCircuitFailures(): int
    {
        return $this->circuitFailures;
    }
    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }
    public function getCircuitOpenedAt(): ?DateTimeImmutable
    {
        return $this->circuitOpenedAt;
    }
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function configure(bool $enabled, array $featureFlags = []): void
    {
        if (array_filter($featureFlags, 'is_bool') !== $featureFlags) {
            throw new DomainException('Managed RAG feature flags must be boolean.');
        }
        $this->enabled = $enabled;
        $this->featureFlags = $featureFlags;
        $this->status = $enabled ? RagConnectionStatus::CONFIGURED : RagConnectionStatus::DISABLED;
        $this->errorCode = null;
        $this->touch();
    }

    public function setFeatureFlag(string $key, bool $enabled): void
    {
        if ($key === '' || preg_match('/^[a-z0-9_]{3,64}$/', $key) !== 1) {
            throw new DomainException('Invalid managed RAG feature flag.');
        }

        $this->featureFlags[$key] = $enabled;
        $this->touch();
    }

    public function markReady(): void
    {
        $this->status = RagConnectionStatus::READY;
        $this->errorCode = null;
        $this->closeCircuit();
    }

    /**
     * A platform administrator has replaced the provider credentials. The
     * next request must be allowed to verify them, but this does not pretend
     * that the replacement has already succeeded remotely.
     */
    public function requestVerification(): void
    {
        if (!$this->enabled) {
            return;
        }
        $this->status = RagConnectionStatus::CONFIGURED;
        $this->errorCode = null;
        $this->closeCircuit();
    }

    public function recordFailure(string $safeCode, int $threshold = 5): void
    {
        if (preg_match('/^[A-Z0-9_]{3,64}$/', $safeCode) !== 1 || $threshold < 1) {
            throw new DomainException('Unsafe managed RAG failure state.');
        }
        $this->errorCode = $safeCode;
        $this->status = RagConnectionStatus::DEGRADED;
        $this->circuitFailures++;
        if ($this->circuitFailures >= $threshold) {
            $this->circuitState = RagCircuitState::OPEN;
            $this->circuitOpenedAt = new DateTimeImmutable();
        }
        $this->touch();
    }

    public function halfOpenCircuit(): void
    {
        $this->circuitState = RagCircuitState::HALF_OPEN;
        $this->touch();
    }

    public function revoke(): void
    {
        $this->enabled = false;
        $this->status = RagConnectionStatus::REVOKED;
        $this->circuitState = RagCircuitState::OPEN;
        $this->circuitOpenedAt = new DateTimeImmutable();
        $this->touch();
    }

    private function closeCircuit(): void
    {
        $this->circuitState = RagCircuitState::CLOSED;
        $this->circuitFailures = 0;
        $this->circuitOpenedAt = null;
        $this->touch();
    }

    private function touch(): void
    {
        $this->updatedAt = new DateTimeImmutable();
    }
}
