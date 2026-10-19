<?php

declare(strict_types=1);

namespace Watch\Application\Services;

use DateTimeImmutable;
use Watch\Domain\Entities\WatchWorkerHeartbeatEntity;
use Watch\Domain\Observability\WatchTelemetryInterface;
use Watch\Domain\Repositories\WatchRepositoryInterface;
use Watch\Domain\Repositories\WatchRunRepositoryInterface;
use Watch\Domain\Repositories\WatchWorkerHeartbeatRepositoryInterface;
use Watch\Domain\ValueObjects\WatchHealth;
use Watch\Domain\ValueObjects\WatchRunStatus;
use Watch\Domain\ValueObjects\WatchStatus;

final readonly class WatchDiagnosticsService
{
    public function __construct(
        private WatchRepositoryInterface $watches,
        private WatchRunRepositoryInterface $runs,
        private WatchWorkerHeartbeatRepositoryInterface $heartbeats,
        private WatchTelemetryInterface $telemetry,
        private WatchSchedulerHealthProbe $scheduler,
    ) {
    }

    /** @return array<string,mixed> */
    public function summary(?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable();
        $workers = [];
        foreach ($this->heartbeats as $heartbeat) {
            if (!$heartbeat instanceof WatchWorkerHeartbeatEntity) {
                continue;
            }
            $age = max(0, $now->getTimestamp() - $heartbeat->getLastSeenAt()->getTimestamp());
            $workers[] = [
                'name' => $heartbeat->getWorkerName(),
                'task_queue' => $heartbeat->getTaskQueue(),
                'reported_status' => $heartbeat->getStatus(),
                'health' => $age <= 120 && $heartbeat->getStatus() === 'healthy'
                    ? 'healthy'
                    : 'stale',
                'age_seconds' => $age,
                'last_seen_at' => $heartbeat->getLastSeenAt()->format(DATE_ATOM),
                'metadata' => $heartbeat->getMetadata(),
            ];
        }
        $orchestrator = strtolower(trim((string) env('WATCH_ORCHESTRATOR', 'local')));
        if (!in_array($orchestrator, ['local', 'queued', 'temporal'], true)) { $orchestrator = 'local'; }
        $healthyWorkers = count(array_filter(
            $workers,
            static fn(array $worker): bool => $worker['health'] === 'healthy',
        ));

        return [
            'object' => 'watch_diagnostics',
            'generated_at' => $now->format(DATE_ATOM),
            'orchestrator' => $orchestrator,
            'scheduler' => $this->scheduler->status($now),
            'worker_health' => $orchestrator !== 'temporal'
                ? 'not_required'
                : ($healthyWorkers > 0 ? 'healthy' : 'unavailable'),
            'watches' => [
                'active' => $this->watches->countByStatus(WatchStatus::ACTIVE),
                'paused' => $this->watches->countByStatus(WatchStatus::PAUSED),
                'error' => $this->watches->countByHealth(WatchHealth::ERROR),
                'degraded' => $this->watches->countByHealth(WatchHealth::DEGRADED),
            ],
            'runs_24h' => [
                'failed' => $this->runs->countByStatusSince(WatchRunStatus::FAILED, $now->modify('-24 hours')),
                'partial' => $this->runs->countByStatusSince(WatchRunStatus::PARTIAL, $now->modify('-24 hours')),
            ],
            'usage_30d' => $this->runs->usageSince($now->modify('-30 days')),
            'workers' => $workers,
            'telemetry' => $this->telemetry->configuration(),
            'retention' => ['raw_days' => 90, 'metadata_months' => 24],
        ];
    }
}
