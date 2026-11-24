<?php

declare(strict_types=1);

namespace Microsoft\Application\SharePoint;

use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\Import\SharePointImportService;
use Microsoft\Domain\Entities\SharePointSourceScopeEntity;
use Microsoft\Domain\Repositories\SharePointDocumentProvenanceRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\SharePointProvenanceState;
use Microsoft\Domain\ValueObjects\SharePointResourceState;
use Microsoft\Domain\ValueObjects\SharePointSourceState;
use Psr\Log\LoggerInterface;
use Rag\Application\Services\ManagedRagIngestionService;
use Rag\Application\Services\RagPlatformReadinessService;
use Throwable;

/** Enumerates one selected source and queues changed files idempotently. */
final readonly class SharePointSourceSynchronizationService
{
    private const DEFAULT_BATCH_ITEMS = 200;
    private const MAX_ISSUES = 2000;

    public function __construct(
        private SharePointBrowserInterface $browser,
        private SharePointImportService $imports,
        private SharePointDocumentProvenanceRepositoryInterface $provenance,
        private ManagedRagIngestionService $managedRag,
        private RagPlatformReadinessService $platform,
        private SharePointSourceStatusService $status,
        private EntityManagerInterface $em,
        private ?LoggerInterface $logger = null,
    ) {}

    public function synchronize(SharePointSourceScopeEntity $source): void
    {
        $db = $this->em->getConnection();
        if ($db->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform) {
            $lock = 'sharepoint-sync-' . (string) $source->getId();
            if ((int) $db->fetchOne('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) {
                return;
            }
            try {
                // Another worker may have advanced the cursor since selection.
                $this->em->refresh($source);
                $this->synchronizeLocked($source);
            } finally {
                $db->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
            }
            return;
        }
        $this->synchronizeLocked($source);
    }

    private function synchronizeLocked(SharePointSourceScopeEntity $source): void
    {
        if ($source->getState() === SharePointSourceState::SUSPENDED) {
            return;
        }
        $workspace = $source->getWorkspace();
        if (!$this->platform->workspace($workspace, true)['ready']) {
            $source->markActionRequired('KNOWLEDGE_SERVICE_CONFIGURATION_REQUIRED');
            $this->em->flush();
            return;
        }
        $connection = $source->getConnection();
        $clientId = $connection->getServiceClientId();
        if (!$connection->isActive() || $clientId === null) {
            $source->markActionRequired('MICROSOFT_SERVICE_CONFIGURATION_REQUIRED');
            $this->em->flush();
            return;
        }

        $context = new GraphSecurityContext(
            $workspace->getId(), $connection->getId(), $connection->getTenantId(), $clientId,
            GraphAccessMode::SERVICE, 'source_sync',
        );
        $binding = $source->getBinding();
        if (!$binding->getSite()->isActive()
            || $binding->getState() !== SharePointResourceState::ACTIVE
            || $binding->getDrive()->getState() !== SharePointResourceState::ACTIVE
        ) {
            $source->markActionRequired('SHAREPOINT_SOURCE_ACCESS_REQUIRED');
            $this->em->flush();
            return;
        }
        $cursor = $this->cursor($source);
        if ($cursor['discovery_complete']) {
            if (!$this->refreshDue($cursor)) {
                $this->status->reconcile($source);
                $this->em->flush();
                return;
            }

            // A completed discovery is a snapshot, not a permanent stop. Start
            // a fresh, idempotent pass so newly added and removed SharePoint
            // files are reflected without re-ingesting unchanged documents.
            $cursor['pending'] = [['parent' => $binding->getFolderItemId(), 'continuation' => null]];
            $cursor['seen'] = [];
            $cursor['progress'] = ['discovered' => 0, 'skipped' => 0, 'failed' => 0, 'deleted' => 0, 'deferred' => 0];
            $cursor['discovery_complete'] = false;
            // The finished pass stays readable while the new one runs.
            $cursor['last_issues'] = $cursor['issues'];
            $cursor['issues'] = [];
        }
        $budget = min(500, max(20, (int) (env('SHAREPOINT_SYNC_BATCH_ITEMS') ?: self::DEFAULT_BATCH_ITEMS)));
        $deadline = microtime(true) + 15;
        $processed = 0;
        $current = null;
        try {
            while ($cursor['pending'] !== [] && $processed < $budget && microtime(true) < $deadline) {
                /** @var array{parent:string,continuation:?string,offset?:int} $current */
                $current = array_shift($cursor['pending']);
                $page = $this->browser->children(
                    $context,
                    $binding->getDrive(),
                    $current['parent'],
                    $current['continuation'],
                    // nextLink retains the page size of the original Graph request.
                    // Keep that size stable across batches and checkpoint within a page.
                    100,
                    $binding->getFolderItemId(),
                );
                $offset = max(0, (int) ($current['offset'] ?? 0));
                $deferred = false;
                foreach ($page->items as $index => $item) {
                    if ($index < $offset) {
                        continue;
                    }
                    // A slow but successful first Graph page must advance the
                    // cursor. Otherwise each batch can spend its entire time
                    // fetching that same page and never process a single item.
                    if ($processed >= $budget || ($processed > 0 && microtime(true) >= $deadline)) {
                        break;
                    }
                    if ($item->folder) {
                        $processed++;
                        if ($binding->includesSubfolders()) {
                            $cursor['progress']['discovered']++;
                            $cursor['pending'][] = ['parent' => $item->id, 'continuation' => null];
                        }
                        $current['offset'] = $index + 1;
                        continue;
                    }
                    try {
                        $this->imports->request(
                            $workspace->getOwner(),
                            $binding,
                            $context,
                            $item->id,
                            $item->etag,
                            substr(hash('sha256', (string) $source->getId() . ':' . $item->id . ':' . ($item->etag ?? '')), 0, 64),
                        );
                        $processed++;
                        $cursor['progress']['discovered']++;
                        $cursor['seen'][$item->id] = true;
                    } catch (DomainException $error) {
                        if ($this->isCapacityDeferred($error)) {
                            // Resume at this item without duplicating earlier folders or
                            // progress counters when the persistent queue is full.
                            $cursor['progress']['deferred']++;
                            $deferred = true;
                            break;
                        }
                        $processed++;
                        $cursor['progress']['discovered']++;
                        $cursor['seen'][$item->id] = true;
                        $bucket = $this->reservationFailureBucket($error);
                        $cursor['progress'][$bucket]++;
                        // The owner sees which files stay out and why, by name:
                        // only a count was kept, mixed with files already imported.
                        $issue = $this->issueReason($error, $item);
                        if ($issue !== null && count($cursor['issues']) < self::MAX_ISSUES) {
                            $cursor['issues'][$item->id] = [
                                'name' => mb_substr($item->displayName, 0, 255),
                                'reason' => $issue,
                                'url' => $item->webUrl,
                            ];
                        }
                        if ($bucket === 'failed') {
                            $cursor['reported'] = $this->reportRefusal(
                                $source,
                                $error,
                                $item->id,
                                $item->etag,
                                $cursor['reported'],
                            );
                        }
                    }
                    $current['offset'] = $index + 1;
                }
                if (($current['offset'] ?? 0) < count($page->items)) {
                    array_unshift($cursor['pending'], $current);
                } elseif ($page->continuation !== null) {
                    array_unshift($cursor['pending'], [
                        'parent' => $current['parent'],
                        'continuation' => $page->continuation,
                    ]);
                }
                $current = null;
                if ($deferred) {
                    break;
                }
            }
            $cursor['discovery_complete'] = $cursor['pending'] === [];
            if ($cursor['discovery_complete']) {
                $cursor['last_completed_at'] = (new \DateTimeImmutable())->format(DATE_ATOM);
                $this->reconcileRemovedDocuments($source, $cursor, $context);
            }
            $source->markPreparing($this->encodeCursor($cursor));
            $this->status->reconcile($source);
        } catch (Throwable $error) {
            if ($current !== null) {
                array_unshift($cursor['pending'], $current);
            }
            $code = $error instanceof GraphClientException ? $error->publicCode : 'SOURCE_SYNC_INTERRUPTED';
            // Said once per cause (trou n°18): a source still interrupted for the same reason stays quiet.
            $repeat = $source->getState() === SharePointSourceState::INTERRUPTED
                && $source->getErrorCode() === $code;
            $source->markPreparing($this->encodeCursor($cursor));
            if (!$repeat) {
                // Keep diagnostics free of document names, URLs and service credentials.
                $this->logger?->warning('sharepoint_source_sync_interrupted', [
                    'source_ref' => substr(hash('sha256', (string) $source->getId()), 0, 16),
                    'exception' => $error::class,
                    'code' => $code,
                ]);
            }
            $source->markInterrupted($code);
        }
        $this->em->flush();
    }

    /** @return array{pending:list<array{parent:string,continuation:?string,offset?:int}>,seen:array<string,bool>,progress:array{discovered:int,skipped:int,failed:int,deleted:int,deferred:int},discovery_complete:bool,last_completed_at:?string,issues:array<string,array{name:string,reason:string,url:string}>,last_issues:array<string,array{name:string,reason:string,url:string}>} */
    private function cursor(SharePointSourceScopeEntity $source): array
    {
        $decoded = json_decode((string) $source->getSyncCursor(), true);
        if (!is_array($decoded) || ($decoded['version'] ?? null) !== 1) {
            return [
                'pending' => [['parent' => $source->getBinding()->getFolderItemId(), 'continuation' => null]],
                'seen' => [],
                'progress' => ['discovered' => 0, 'skipped' => 0, 'failed' => 0, 'deleted' => 0, 'deferred' => 0],
                'discovery_complete' => false,
                'last_completed_at' => null,
                'issues' => [],
                'last_issues' => [],
                'reported' => [],
            ];
        }

        return [
            'pending' => is_array($decoded['pending'] ?? null) ? array_values($decoded['pending']) : [],
            'seen' => self::listOf($decoded, 'seen'),
            'progress' => array_replace(
                ['discovered' => 0, 'skipped' => 0, 'failed' => 0, 'deleted' => 0, 'deferred' => 0],
                is_array($decoded['progress'] ?? null) ? $decoded['progress'] : [],
            ),
            'discovery_complete' => (bool) ($decoded['discovery_complete'] ?? false),
            'last_completed_at' => is_string($decoded['last_completed_at'] ?? null) ? $decoded['last_completed_at'] : null,
            'issues' => self::listOf($decoded, 'issues'),
            'last_issues' => self::listOf($decoded, 'last_issues'),
            'reported' => self::listOf($decoded, 'reported'),
        ];
    }

    /** @return array<mixed> the cursor's entry, or nothing when missing or damaged */
    private static function listOf(array $decoded, string $key): array
    {
        return is_array($decoded[$key] ?? null) ? $decoded[$key] : [];
    }

    /**
     * Files the latest passes left out, by name: the running pass over the
     * finished one, so the list is whole while a pass is under way.
     *
     * @return array<string,array{name:string,reason:string,url:string}>
     */
    public static function issues(SharePointSourceScopeEntity $source): array
    {
        $cursor = json_decode((string) $source->getSyncCursor(), true);
        if (!is_array($cursor)) {
            return [];
        }
        $current = is_array($cursor['issues'] ?? null) ? $cursor['issues'] : [];
        $last = is_array($cursor['last_issues'] ?? null) && !($cursor['discovery_complete'] ?? false)
            ? $cursor['last_issues'] : [];

        return $current + $last;
    }

    /** Why a file stays out, or null when it is simply already there. */
    private function issueReason(DomainException $error, SharePointItem $item): ?string
    {
        $message = strtolower($error->getMessage());

        return match (true) {
            str_contains($message, 'already imported'), str_contains($message, 'already bound'),
            str_contains($message, 'changed before import') => null,
            str_contains($message, 'not supported') => 'UNSUPPORTED_TYPE',
            str_contains($message, 'outside the import policy') => $item->size < 1 ? 'FILE_EMPTY' : 'FILE_TOO_LARGE',
            str_contains($message, 'mime type does not match') => 'IMPORT_MIME_MISMATCH',
            default => 'DISCOVERY_FAILED',
        };
    }

    private function refreshDue(array $cursor): bool
    {
        $completedAt = $cursor['last_completed_at'] ?? null;
        if (!is_string($completedAt) || $completedAt === '') {
            // Existing completed cursors predate this field: refresh them once
            // immediately instead of requiring manual reconfiguration.
            return true;
        }
        try {
            $last = new \DateTimeImmutable($completedAt);
        } catch (\Exception) {
            return true;
        }
        $seconds = max(60, min(3600, (int) (env('SHAREPOINT_SYNC_REFRESH_SECONDS') ?: 300)));

        return $last <= (new \DateTimeImmutable())->modify(sprintf('-%d seconds', $seconds));
    }

    /**
     * A file refused by the import policy is written to the log once per version (trou n°18):
     * every pass met the same oversized or empty files again, about 560 lines a day for one source.
     * The owner still sees them, by name, among the files left out.
     *
     * @param array<string,string> $reported the version last reported, by item id
     * @return array<string,string>
     */
    private function reportRefusal(
        SharePointSourceScopeEntity $source,
        DomainException $error,
        string $itemId,
        ?string $etag,
        array $reported,
    ): array {
        $version = $etag ?? '';
        if (($reported[$itemId] ?? null) === $version) {
            return $reported;
        }
        $this->logger?->warning('sharepoint_source_reservation_failed', [
            'source_ref' => substr(hash('sha256', (string) $source->getId()), 0, 16),
            'reason' => match ($error->getMessage()) {
                'SharePoint file is outside the import policy.' => 'FILE_SIZE_OR_EMPTY',
                'SharePoint file MIME type does not match its extension.' => 'FILE_MIME_MISMATCH',
                'SharePoint source changed before import reservation.' => 'SOURCE_CHANGED',
                'SharePoint import cannot be requeued after service recovery.' => 'RETRIES_EXHAUSTED',
                default => 'RESERVATION_REJECTED',
            },
        ]);
        $reported[$itemId] = $version;

        // ponytail: the 1 000 latest refusals are remembered; an older one would be logged once more.
        return array_slice($reported, -1000, null, true);
    }

    private function encodeCursor(array $cursor): string
    {
        return json_encode(['version' => 1, ...$cursor], JSON_THROW_ON_ERROR);
    }

    private function reservationFailureBucket(DomainException $error): string
    {
        $message = strtolower($error->getMessage());
        if (
            str_contains($message, 'already imported')
            || str_contains($message, 'already bound')
            || str_contains($message, 'unsupported')
            || str_contains($message, 'not supported')
            || str_contains($message, 'not allowed')
        ) {
            return 'skipped';
        }

        return 'failed';
    }

    private function isCapacityDeferred(DomainException $error): bool
    {
        return str_contains(strtolower($error->getMessage()), 'capacity is temporarily exhausted');
    }

    private function reconcileRemovedDocuments(SharePointSourceScopeEntity $source, array &$cursor, GraphSecurityContext $context): void
    {
        foreach ($this->provenance->listForBinding($source->getWorkspace()->getId(), $source->getBinding()->getId()) as $record) {
            if ($record->getState() !== SharePointProvenanceState::CURRENT || isset($cursor['seen'][$record->getItemId()])) {
                continue;
            }
            // Children pagination is not a consistent snapshot while users move
            // files. Confirm absence with the service identity before a deletion.
            try {
                $this->browser->itemWithinRoot($context, $record->getDrive(),
                    $record->getItemId(), $source->getBinding()->getFolderItemId());
                continue;
            } catch (GraphClientException $error) {
                if (!in_array($error->httpStatus, [404, 410], true)
                    && $error->publicCode !== 'SHAREPOINT_ITEM_UNAVAILABLE'
                ) {
                    throw $error;
                }
            }
            $record->markSourceMissing();
            try {
                $this->managedRag->remove($record);
            } catch (Throwable) {
                // The remote reconciliation worker will retry an uncertain deletion.
            }
            $cursor['progress']['deleted']++;
        }
    }
}
