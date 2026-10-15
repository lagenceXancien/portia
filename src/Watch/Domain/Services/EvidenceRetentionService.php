<?php

declare(strict_types=1);

namespace Watch\Domain\Services;

use DateTimeImmutable;
use Watch\Domain\Repositories\WatchDocumentRepositoryInterface;

final class EvidenceRetentionService
{
    public function __construct(
        private WatchDocumentRepositoryInterface $documents,
        private EvidenceStorageInterface $storage,
    ) {
    }

    public function purge(?DateTimeImmutable $now = null, int $batchSize = 100): EvidenceRetentionResult
    {
        $now ??= new DateTimeImmutable();
        $evidenceDeleted = 0;

        foreach ($this->documents->evidenceExpiredBefore($now, $batchSize) as $document) {
            $key = $document->getEvidenceKey();
            if ($key === null) {
                continue;
            }
            $this->storage->delete($key);
            $document->forgetEvidence($now);
            ++$evidenceDeleted;
        }

        if ($evidenceDeleted > 0) {
            $this->documents->flush();
        }

        $metadataDeleted = $this->documents->purgeMetadataExpiredBefore($now, $batchSize);
        if ($metadataDeleted > 0) {
            $this->documents->flush();
        }

        return new EvidenceRetentionResult($evidenceDeleted, $metadataDeleted);
    }
}
