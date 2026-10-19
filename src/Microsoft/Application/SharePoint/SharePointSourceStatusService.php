<?php

declare(strict_types=1);

namespace Microsoft\Application\SharePoint;

use Cron\Application\Services\SchedulerHealthProbe;
use Microsoft\Domain\Entities\SharePointSourceScopeEntity;
use Microsoft\Domain\Repositories\SharePointImportJobRepositoryInterface;
use Microsoft\Domain\ValueObjects\SharePointImportState;
use Microsoft\Domain\ValueObjects\SharePointSourceState;
use Microsoft\Domain\ValueObjects\SharePointResourceState;
use Rag\Application\Services\RagPlatformReadinessService;
use Rag\Domain\Repositories\RagRemoteDocumentRepositoryInterface;
use Rag\Domain\ValueObjects\RagDocumentStatus;

final readonly class SharePointSourceStatusService
{
    public function __construct(
        private SharePointImportJobRepositoryInterface $jobs,
        private RagRemoteDocumentRepositoryInterface $documents,
        private SchedulerHealthProbe $scheduler,
        private RagPlatformReadinessService $platform,
    ) {
    }

    /** @return array{state:string,reason:string,action:?string,progress:array<string,int>,last_progress_at:string,is_syncing:bool} */
    public function snapshot(SharePointSourceScopeEntity $source): array
    {
        $progress = $this->cursorProgress($source->getSyncCursor());
        $progress += ['discovered' => 0, 'queued' => 0, 'processing' => 0, 'indexing' => 0, 'ready' => 0, 'skipped' => 0, 'failed' => 0, 'deleted' => 0, 'deferred' => 0];
        $recentProcessing = false;
        // Discovery failures predate job creation. Keep them visible instead
        // of presenting a total that only nine import-job reasons explain.
        $failures = $progress['failed'] > 0 ? ['DISCOVERY_FAILED' => $progress['failed']] : [];
        $progressCutoff = new \DateTimeImmutable('-25 minutes');
        $bindingId = $source->getBinding()->getId();
        $jobs = $this->jobs->listForBinding($source->getWorkspace()->getId(), $bindingId);
        foreach ($jobs as $job) {
            if ($job->getState() === SharePointImportState::FAILED) {
                $code = $job->getErrorCode() ?? 'IMPORT_FAILED';
                $failures[$code] = ($failures[$code] ?? 0) + 1;
            }
            if (in_array($job->getState(), [
                SharePointImportState::DOWNLOADING, SharePointImportState::SCANNING,
                SharePointImportState::EXTRACTING, SharePointImportState::INDEXING,
            ], true) && $job->getUpdatedAt() >= $progressCutoff) {
                $recentProcessing = true;
            }
            match ($job->getState()) {
                SharePointImportState::QUEUED, SharePointImportState::RETRY_WAIT => $progress['queued']++,
                SharePointImportState::DOWNLOADING, SharePointImportState::SCANNING,
                SharePointImportState::EXTRACTING, SharePointImportState::INDEXING => $progress['processing']++,
                SharePointImportState::FAILED => $progress['failed']++,
                default => null,
            };
        }
        $remoteProcessing = 0;
        foreach ($this->documents->listForBinding($source->getWorkspace()->getId(), $bindingId) as $document) {
            if ($document->getStatus() === RagDocumentStatus::FAILED) {
                $failures['INDEXING_FAILED'] = ($failures['INDEXING_FAILED'] ?? 0) + 1;
            }
            if (in_array($document->getStatus(), [
                RagDocumentStatus::PENDING, RagDocumentStatus::INDEXING, RagDocumentStatus::UNKNOWN_OUTCOME,
            ], true) && $document->getUpdatedAt() >= $progressCutoff) {
                $recentProcessing = true;
            }
            match ($document->getStatus()) {
                RagDocumentStatus::READY => $progress['ready']++,
                RagDocumentStatus::PENDING, RagDocumentStatus::INDEXING, RagDocumentStatus::UNKNOWN_OUTCOME => $this->markRemoteProcessing($progress, $remoteProcessing),
                RagDocumentStatus::FAILED => $progress['failed']++,
                RagDocumentStatus::DELETED => $progress['deleted']++,
                default => null,
            };
        }
        $discoveryComplete = $progress['discovery_complete'] ?? 0;
        unset($progress['discovery_complete']);
        $syncing = !$discoveryComplete || $progress['queued'] > 0 || $progress['processing'] > 0 || $remoteProcessing > 0;
        $platform = $this->platform->workspace($source->getWorkspace(), true);
        $scheduler = $this->scheduler->status();

        [$state, $reason, $action] = match (true) {
            $source->getState() === SharePointSourceState::SUSPENDED => ['suspended', 'SOURCE_SUSPENDED', null],
            !$source->getConnection()->isActive()
                || !$source->getBinding()->getSite()->isActive()
                || $source->getBinding()->getState() !== SharePointResourceState::ACTIVE
                || $source->getBinding()->getDrive()->getState() !== SharePointResourceState::ACTIVE
                => ['action_required', 'SHAREPOINT_SOURCE_ACCESS_REQUIRED', 'contact_admin'],
            !$platform['ready'] => ['action_required', 'KNOWLEDGE_SERVICE_CONFIGURATION_REQUIRED', 'contact_admin'],
            // A long document import can legitimately outlive the heartbeat window.
            // Report that work as preparation; only call the scheduler interrupted
            // while bounded, recent processing is still in flight. Old pending
            // records cannot conceal an absent worker indefinitely.
            $scheduler['health'] !== 'healthy' && $syncing && !$recentProcessing
                => ['interrupted', 'AUTOMATIC_PROCESSING_UNAVAILABLE', 'contact_admin'],
            $source->getState() === SharePointSourceState::INTERRUPTED
                && $source->getErrorCode() === 'AUTOMATIC_PROCESSING_UNAVAILABLE'
                && $syncing => ['preparing', 'DOCUMENTS_INDEXING', null],

            $source->getState() === SharePointSourceState::ACTION_REQUIRED => [
                'action_required',
                $source->getErrorCode() ?? 'SOURCE_REVIEW_REQUIRED',
                $this->actionFor($source->getErrorCode()),
            ],
            $source->getState() === SharePointSourceState::INTERRUPTED => [
                'interrupted',
                $source->getErrorCode() ?? 'SOURCE_PROCESSING_FAILED',
                'retry',
            ],
            $progress['ready'] > 0 => ['available', $progress['failed'] > 0 ? 'SOURCE_PARTIAL' : ($syncing ? 'SOURCE_UPDATING' : 'SOURCE_READY'), $progress['failed'] > 0 ? 'review_files' : null],
            $syncing => ['preparing', 'DOCUMENTS_INDEXING', null],
            $progress['failed'] > 0 => ['interrupted', 'SOURCE_PROCESSING_FAILED', 'retry'],
            default => ['action_required', 'NO_COMPATIBLE_DOCUMENTS', 'review_files'],
        };

        return [
            'state' => $state,
            'reason' => $reason,
            'action' => $action,
            'progress' => array_intersect_key($progress, array_flip(['discovered', 'queued', 'processing', 'indexing', 'ready', 'skipped', 'failed', 'deleted', 'deferred'])),
            'last_progress_at' => $source->getUpdatedAt()->format(DATE_ATOM),
            'is_syncing' => $syncing,
            'failure_counts' => $failures,
        ];
    }

    public function reconcile(SharePointSourceScopeEntity $source): array
    {
        $status = $this->snapshot($source);
        match ($status['state']) {
            'available' => $source->markAvailable($source->getSyncCursor()),
            'preparing' => $source->getState() === SharePointSourceState::PREPARING
                ? null
                : $source->markPreparing($source->getSyncCursor()),
            'action_required' => $source->markActionRequired($status['reason']),
            'interrupted' => $source->markInterrupted($status['reason']),
            default => null,
        };

        return $status;
    }

    /** @return array<string,int> */
    private function cursorProgress(?string $cursor): array
    {
        if ($cursor === null || $cursor === '') {
            return [];
        }
        $decoded = json_decode($cursor, true);
        $progress = is_array($decoded) && is_array($decoded['progress'] ?? null) ? $decoded['progress'] : [];
        $progress['discovery_complete'] = (int) (is_array($decoded) && ($decoded['discovery_complete'] ?? false));

        return array_map(static fn(mixed $value): int => max(0, (int) $value), $progress);
    }

    private function actionFor(?string $reason): string
    {
        return match ($reason) {
            'MICROSOFT_RECONNECT_REQUIRED' => 'reconnect_microsoft',
            'NO_COMPATIBLE_DOCUMENTS' => 'review_files',
            default => 'contact_admin',
        };
    }

    /** @param array<string,int> $progress */
    private function markRemoteProcessing(array &$progress, int &$remoteProcessing): null
    {
        $remoteProcessing++;
        $progress['indexing']++;
        return null;
    }
}
