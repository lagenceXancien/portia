<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Listeners;

use Cron\Domain\Events\CronEvent;
use Microsoft\Domain\Repositories\SharePointImportJobRepositoryInterface;
use Microsoft\Infrastructure\Commands\ProcessSharePointImportCommand;
use Throwable;
use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Infrastructure\Temporal\SharePointImportWorkflowLauncher;

final class ProcessSharePointImports
{
    public function __construct(
        private SharePointImportJobRepositoryInterface $jobs,
        private ProcessSharePointImportCommand $process,
        private EntityManagerInterface $em,
        private ?SharePointImportWorkflowLauncher $temporal = null,
        private ?\Psr\Log\LoggerInterface $logger = null,
    ) {
    }

    public function __invoke(CronEvent $event): void
    {
        // Never let an import failure skip the cron listeners that follow.
        try {
            $this->run();
        } catch (Throwable $error) {
            $this->logger?->error('sharepoint_import_batch_failed', ['error_class' => $error::class]);
        }
    }

    private function run(): void
    {
        $now = new \DateTimeImmutable();
        foreach ($this->jobs->listInterruptedBefore($now->modify('-25 minutes'), 100) as $job) {
            $this->process->recoverInterrupted($job, $now, $now->modify('-25 minutes'));
        }
        $this->em->flush();
        // Cron remains the sole scheduler. In durable mode it only submits
        // opaque import ids to Temporal; workers perform the file transfer.
        $temporalPilotWorkspaces = strtolower((string) env('SHAREPOINT_IMPORT_ORCHESTRATOR', 'standard')) === 'temporal'
            ? $this->temporalPilotWorkspaces() : [];
        if ($temporalPilotWorkspaces !== []) {
            $launcher = $this->temporal ?? new SharePointImportWorkflowLauncher();
            $submissionDeadline = microtime(true) + 20;
            foreach ($this->jobs->listProcessable(200) as $job) {
                if (!in_array((string) $job->getWorkspace()->getId(), $temporalPilotWorkspaces, true)) {
                    continue;
                }
                if (microtime(true) >= $submissionDeadline) { break; }
                try {
                    $launcher->start((string) $job->getId());
                } catch (Throwable) {
                    $this->logger?->warning('sharepoint_import_orchestrator_unavailable', [
                        'code' => 'TEMPORAL_SUBMISSION_UNAVAILABLE',
                        'workspace_ref' => substr(hash('sha256', (string) $job->getWorkspace()->getId()), 0, 16),
                    ]);
                    // Stop this batch when Temporal is unavailable; retry on the next cron pass.
                    break;
                }
            }
        }
        $workspaceCounts = [];
        $tenantCounts = [];
        $processed = 0;
        $deadline = microtime(true) + max(1, min(120, (int) env('SHAREPOINT_IMPORT_BATCH_SECONDS', '30')));
        $batchSize = max(1, min(10, (int) env('SHAREPOINT_IMPORT_BATCH_SIZE', '2')));
        foreach ($this->jobs->listProcessable(100) as $job) {
            if (microtime(true) >= $deadline) { break; }
            $workspace = (string) $job->getWorkspace()->getId();
            if (in_array($workspace, $temporalPilotWorkspaces, true)) {
                continue;
            }
            $tenant = $job->getBinding()->getSite()->getConnection()->getTenantId()->value;
            if (($workspaceCounts[$workspace] ?? 0) >= 1 || ($tenantCounts[$tenant] ?? 0) >= 2) {
                continue;
            }
            try {
                ($this->process)((string) $job->getId());
            } catch (Throwable $error) {
                $this->logger?->warning('sharepoint_standard_import_interrupted', [
                    'job_id' => (string) $job->getId(),
                    'error_type' => $error::class,
                ]);
            }
            $workspaceCounts[$workspace] = ($workspaceCounts[$workspace] ?? 0) + 1;
            $tenantCounts[$tenant] = ($tenantCounts[$tenant] ?? 0) + 1;
            if (++$processed >= $batchSize) {
                break;
            }
        }
    }

    /** @return list<string> */
    private function temporalPilotWorkspaces(): array
    {
        $raw = (string) env('SHAREPOINT_TEMPORAL_PILOT_WORKSPACE_IDS', '');

        return array_values(array_unique(array_filter(array_map(
            static fn (string $id): string => trim($id),
            explode(',', $raw),
        ), static fn (string $id): bool => $id !== '')));
    }
}
