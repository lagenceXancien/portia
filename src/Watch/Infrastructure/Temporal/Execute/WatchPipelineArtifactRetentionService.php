<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use DateTimeImmutable;
use Watch\Domain\Repositories\WatchRunRepositoryInterface;

final class WatchPipelineArtifactRetentionService
{
    public function __construct(
        private WatchRunRepositoryInterface $runs,
        private WatchPipelineArtifactStore $artifacts,
    ) {
    }

    public function purge(?DateTimeImmutable $now = null, int $batchSize = 100): int
    {
        $now ??= new DateTimeImmutable();
        $deleted = 0;
        foreach ($this->runs->pipelineArtifactsExpiredBefore($now->modify('-24 months'), $batchSize) as $run) {
            $this->artifacts->deleteRun((string) $run->getId());
            $run->setPipelineArtifactsDeletedAt($now);
            ++$deleted;
        }
        if ($deleted > 0) {
            $this->runs->flush();
        }
        return $deleted;
    }
}
