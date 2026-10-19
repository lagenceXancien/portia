<?php

declare(strict_types=1);

namespace Ai\Domain\Entities\Traits;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

trait WebIngestionJobLifecycle
{
    #[ORM\Column(type: Types::STRING, length: 32, name: 'status')]
    private string $status = self::STATUS_PENDING;

    #[ORM\Column(type: Types::INTEGER, name: 'credits_used')]
    private int $creditsUsed = 0;

    #[ORM\Column(type: Types::JSON, name: 'metadata', nullable: true)]
    private ?array $metadata = null;

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getCreditsUsed(): int
    {
        return $this->creditsUsed;
    }

    public function getMetadata(): array
    {
        return is_array($this->metadata) ? $this->metadata : [];
    }

    public function markRunning(?string $providerJobId = null, int $creditsUsed = 0): self
    {
        $this->status = self::STATUS_RUNNING;
        $this->providerJobId = $providerJobId ?: $this->providerJobId;
        $this->creditsUsed += max(0, $creditsUsed);

        return $this;
    }

    public function markLaunching(string $requestKey): self
    {
        $this->status = self::STATUS_LAUNCHING;
        $this->metadata = [
            ...$this->getMetadata(),
            'provider_request_key' => $requestKey,
            'launching_at' => (new DateTimeImmutable())->format(DATE_ATOM),
        ];

        return $this;
    }

    public function isLaunching(): bool
    {
        return $this->status === self::STATUS_LAUNCHING;
    }

    public function markBlockedCredits(string $operation): self
    {
        $this->status = self::STATUS_BLOCKED_CREDITS;
        $this->metadata = [
            ...$this->getMetadata(),
            'error_code' => 'insufficient_credits',
            'blocked_operation' => $operation,
            'blocked_at' => (new DateTimeImmutable())->format(DATE_ATOM),
        ];

        return $this;
    }

    /**
     * Applies state that has already passed the synchronization lease fence.
     *
     * @param array<string,mixed> $metadata
     */
    public function applySynchronizationState(
        string $status,
        int $creditsUsed,
        array $metadata,
    ): self {
        $this->status = $status;
        $this->creditsUsed = max(0, $creditsUsed);
        $this->metadata = [
            ...$this->getMetadata(),
            ...$metadata,
        ];

        return $this;
    }

    /**
     * Records progress on a job that is still running.
     *
     * A crawl finishing at the provider is not the import finishing here:
     * pages are ingested in slices across successive polls, and the reader
     * needs to see that advance rather than a frozen "running".
     *
     * @param array<string,mixed> $metadata
     */
    public function describe(array $metadata): self
    {
        $this->metadata = [...$this->getMetadata(), ...$metadata];

        return $this;
    }

    /**
     * @param array<string,mixed> $metadata
     */
    public function markCompleted(array $metadata = [], int $creditsUsed = 0): self
    {
        $this->status = self::STATUS_COMPLETED;
        $this->creditsUsed += max(0, $creditsUsed);
        $this->metadata = [
            ...$this->getMetadata(),
            ...$metadata,
            'completed_at' => (new DateTimeImmutable())->format(DATE_ATOM),
        ];

        return $this;
    }

    public function markFailed(string $message): self
    {
        $this->status = self::STATUS_FAILED;
        $this->metadata = [
            ...$this->getMetadata(),
            'last_error' => mb_substr($message, 0, 1000),
            'failed_at' => (new DateTimeImmutable())->format(DATE_ATOM),
        ];

        return $this;
    }

    public function isFinished(): bool
    {
        return in_array(
            $this->status,
            [self::STATUS_COMPLETED, self::STATUS_FAILED],
            true,
        );
    }
}
