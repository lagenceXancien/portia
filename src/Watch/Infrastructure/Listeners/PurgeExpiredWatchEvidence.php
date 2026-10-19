<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Listeners;

use Watch\Domain\Services\EvidenceRetentionService;
use Watch\Infrastructure\Temporal\Execute\WatchPipelineArtifactRetentionService;

final class PurgeExpiredWatchEvidence
{
    public function __construct(
        private EvidenceRetentionService $retention,
        private WatchPipelineArtifactRetentionService $pipelineArtifacts,
    ) {
    }

    public function __invoke(): void
    {
        $this->retention->purge(batchSize: 1000);
        $this->pipelineArtifacts->purge(batchSize: 1000);
    }
}
