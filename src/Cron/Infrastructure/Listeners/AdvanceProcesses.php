<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use AgentWork\Infrastructure\Persistence\MissionStore;
use Presentation\Services\ProcessRuns;
use Presentation\Services\ProcessTemplates;

/**
 * Each minute, the processes under way move on (trou n°13): a task done, an Agent finished,
 * the client's answer or a wait over opens the next blocks.
 */
final class AdvanceProcesses
{
    public function __construct(
        private MissionStore $store,
        private ProcessRuns $runs,
    ) {
    }

    public function __invoke(): void
    {
        // The events of folders first (07/11): the processes that start alone on them.
        foreach ($this->store->due('process_event', 100) as $event) {
            try {
                $this->runs->startAlone($event);
            } catch (\Throwable $error) {
                error_log('process event ' . $event['id'] . ': ' . $error->getMessage());
            }
        }
        // The processes on their date (08/11).
        foreach ($this->store->due(ProcessTemplates::SCHEDULE_KIND, 50) as $record) {
            try {
                $this->runs->startScheduled($record);
            } catch (\Throwable $error) {
                error_log('process schedule ' . $record['id'] . ': ' . $error->getMessage());
            }
        }
        foreach ($this->store->due(ProcessRuns::KIND, 100) as $run) {
            try {
                $this->runs->advance($run);
            } catch (\Throwable $error) {
                // One run's trouble must never stop the others, nor the cron's other work.
                error_log('process run ' . $run['id'] . ': ' . $error->getMessage());
            }
        }
    }
}
