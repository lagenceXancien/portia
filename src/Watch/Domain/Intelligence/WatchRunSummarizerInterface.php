<?php

declare(strict_types=1);

namespace Watch\Domain\Intelligence;

use Ai\Domain\ValueObjects\Model;

interface WatchRunSummarizerInterface
{
    /**
     * Writes the lead paragraph of a run from its already verified signals.
     *
     * @param non-empty-list<CorroboratedWatchSignal> $signals
     */
    public function summarize(
        array $signals,
        string $topic,
        Model $model,
        string $language = 'fr',
    ): WatchRunSummaryResult;
}
