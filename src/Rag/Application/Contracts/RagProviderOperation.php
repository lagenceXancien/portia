<?php

declare(strict_types=1);

namespace Rag\Application\Contracts;

final readonly class RagProviderOperation
{
    public function __construct(
        public string $operationId,
        public string $type,
        public string $status,
        public ?string $providerFileId = null,
        public int $percentComplete = 0,
        public ?float $ingestionUnits = null,
        public ?string $safeErrorCode = null,
        public ?\DateTimeImmutable $createdAt = null,
    ) {
    }
}
