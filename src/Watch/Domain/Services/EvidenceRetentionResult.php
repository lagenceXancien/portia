<?php

declare(strict_types=1);

namespace Watch\Domain\Services;

final class EvidenceRetentionResult
{
    public function __construct(
        public readonly int $evidenceDeleted,
        public readonly int $metadataDeleted,
    ) {
    }
}
