<?php

declare(strict_types=1);

namespace Rag\Application\Services;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;
use Microsoft\Domain\Entities\SharePointDocumentProvenanceEntity;
use Microsoft\Domain\Repositories\SharePointDocumentProvenanceRepositoryInterface;
use Rag\Application\Contracts\RagDocumentAccessPolicyInterface;
use Rag\Application\Contracts\RagProviderCredentialProviderInterface;
use Rag\Domain\Entities\RagRemoteDocumentEntity;
use Rag\Domain\Entities\RagWorkspaceConnectionEntity;
use Rag\Domain\Repositories\RagAssistantBindingRepositoryInterface;
use Rag\Domain\Repositories\RagRemoteDocumentRepositoryInterface;
use Rag\Domain\Repositories\RagUsageMetricRepositoryInterface;
use Rag\Domain\Repositories\RagWorkspaceConnectionRepositoryInterface;
use Rag\Domain\ValueObjects\RagProvider;
use Rag\Domain\ValueObjects\RagConnectionStatus;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final readonly class RagControlPlaneService
{
    public function __construct(
        private RagWorkspaceConnectionRepositoryInterface $connections,
        private RagAssistantBindingRepositoryInterface $assistants,
        private RagRemoteDocumentRepositoryInterface $documents,
        private RagUsageMetricRepositoryInterface $usage,
        private RagProviderCredentialProviderInterface $credentials,
        private RagDocumentAccessPolicyInterface $access,
        private OpaqueRagReferenceService $references,
        private ManagedRagIngestionService $ingestion,
        private ReingestSharePointProvenanceService $reingestion,
        private SharePointDocumentProvenanceRepositoryInterface $provenance,
        private EntityManagerInterface $entityManager,
        private ?\Cron\Application\Services\SchedulerHealthProbe $scheduler = null,
    ) {
    }

    /** @return array<string,mixed> */
    public function platformStatus(): array
    {
        // Keep an explicit environment override for controlled deployments,
        // while making the supported protocol a product default.
        $apiVersion = trim((string) (env('PINECONE_API_VERSION') ?: '2026-04'));
        $region = strtolower(trim((string) (env('PINECONE_REGION') ?: 'eu')));
        $credentialReady = false;
        try {
            $credentialReady = $this->credentials->keyFingerprint() !== '';
        } catch (Throwable) {
        }
        $referenceReady = $this->references->hasReferenceKey();
        $checks = [
            ['key' => 'credential', 'label' => __('API key in the server secret'), 'ready' => $credentialReady],
            ['key' => 'reference_key', 'label' => __('Opaque reference key'), 'ready' => $referenceReady],
            ['key' => 'api_version', 'label' => __('Pinecone API 2026-04'), 'ready' => $apiVersion === '2026-04'],
            ['key' => 'region', 'label' => __('European Assistant region'), 'ready' => $region === 'eu'],
            [
                'key' => 'environment_cutoff',
                'label' => __('Server authorization'),
                'ready' => $this->references->environmentEnabled(),
            ],
            [
                'key' => 'operator_cutoff',
                'label' => __('Avatawork authorization'),
                'ready' => $this->references->operatorEnabled(),
            ],
        ];
        $configurationReady = !in_array(false, array_column($checks, 'ready'), true);
        $assistantByWorkspace = [];
        foreach ($this->assistants->listAll() as $assistant) {
            $assistantByWorkspace[(string) $assistant->getWorkspace()->getId()] = $assistant;
        }
        $workspaces = [];
        $remoteOperational = false;
        $remoteVerificationFailed = false;
        foreach ($this->connections->listAll() as $connection) {
            $workspaceId = (string) $connection->getWorkspace()->getId();
            $assistant = $assistantByWorkspace[$workspaceId] ?? null;
            $remoteOperational = $remoteOperational || (
                $connection->isEnabled() && $connection->getStatus() === RagConnectionStatus::READY
            );
            $remoteVerificationFailed = $remoteVerificationFailed || (
                $connection->isEnabled() && $connection->getStatus() === RagConnectionStatus::DEGRADED
            );
            $workspaces[] = [
                'workspace_ref' => substr(hash('sha256', $workspaceId), 0, 12),
                // Admins act per workspace: show which one, not only a hash.
                'workspace_id' => $workspaceId,
                'workspace_name' => $connection->getWorkspace()->getName()->value,
                'healthy' => $this->isHealthy($connection),
                'error_label' => $this->errorLabel($connection),
                'last_failure_at' => $this->isHealthy($connection) ? null : $connection->getUpdatedAt()->format(DATE_ATOM),
                'enabled' => $connection->isEnabled(),
                'region' => $connection->getRegion(),
                'status' => $connection->getStatus()->value,
                'circuit' => $connection->getCircuitState()->value,
                'assistant_status' => $assistant?->getStatus()->value ?? 'not_created',
                'error_code' => $connection->getErrorCode(),
            ];
        }
        $checks[] = [
            'key' => 'remote_service',
            'label' => __('Live service check'),
            'ready' => $remoteOperational,
        ];
        // What keeps AX BRAIN silent although the configuration above is
        // complete. Shown, not counted in `ready`, which other screens use.
        foreach ($this->operationChecks() as $check) {
            $checks[] = $check;
        }
        $since = new DateTimeImmutable('-30 days');

        return [
            'ready' => $configurationReady,
            'credentials_configured' => $credentialReady && $referenceReady,
            // `ready` below deliberately means that the local configuration is
            // complete. A separate value prevents a stored-but-rejected key
            // from being displayed as an operational service.
            'operational' => $remoteOperational,
            'remote_verification_failed' => $remoteVerificationFailed,
            'globally_enabled' => $this->references->globallyEnabled(),
            'operator_enabled' => $this->references->operatorEnabled(),
            'environment_enabled' => $this->references->environmentEnabled(),
            'region' => in_array($region, ['eu', 'us'], true) ? $region : 'invalid',
            'api_version' => $apiVersion,
            'checks' => $checks,
            'workspaces' => $workspaces,
            'usage_30d' => [
                'context_queries' => $this->usage->sumAllSince($since, 'query'),
                'ingestion_units' => $this->usage->sumAllSince($since, 'ingestion_unit'),
            ],
        ];
    }

    /** @return array<string,mixed> */
    public function workspaceStatus(WorkspaceEntity $workspace, UserEntity $actor): array
    {
        $connection = $this->connections->findForWorkspace($workspace->getId(), RagProvider::PINECONE);
        $assistant = $this->assistants->findForWorkspace($workspace->getId());
        $documents = [];
        $integrityWarnings = [];
        foreach ($this->documents->listForWorkspace($workspace->getId()) as $document) {
            try {
                if (!$this->access->canRead($actor, $workspace, $document)) {
                    continue;
                }
                $documents[] = $this->documentStatus($workspace, $document);
            } catch (EntityNotFoundException) {
                $integrityWarnings[] = 'RAG_REMOTE_PROVENANCE_MISSING';
            }
        }
        $localImports = [];
        foreach ($this->provenance->listCurrentForWorkspace($workspace->getId()) as $record) {
            try {
                // New SharePoint ingestions deliberately have no Avatawork file.
                // This section only reports legacy local copies that still need
                // migration or cleanup.
                $legacyDataUnit = $record->getDataUnit();
                if ($legacyDataUnit === null) {
                    continue;
                }
                if (!$this->access->canIngest($actor, $workspace, $record)) {
                    continue;
                }
                $localImports[] = [
                    'id' => (string) $record->getId(),
                    'title' => $record->getSourceName() !== ''
                        ? $record->getSourceName()
                        : $legacyDataUnit->getTitle(),
                ];
            } catch (EntityNotFoundException) {
                $integrityWarnings[] = 'RAG_LOCAL_SOURCE_MISSING';
            }
        }
        $since = new DateTimeImmutable('-30 days');

        return [
            'global_ready' => $this->platformStatus()['ready'],
            'globally_enabled' => $this->references->globallyEnabled(),
            'enabled' => $connection?->isEnabled() ?? false,
            'region' => $connection?->getRegion() ?? strtolower((string) (env('PINECONE_REGION') ?: 'eu')),
            'connection_status' => $connection?->getStatus()->value ?? 'not_configured',
            'circuit' => $connection?->getCircuitState()->value ?? 'closed',
            'assistant_status' => $assistant?->getStatus()->value ?? 'not_created',
            'assistant_updated_at' => $assistant?->getUpdatedAt()->format(DATE_ATOM),
            'documents' => $documents,
            'local_imports' => $localImports,
            'integrity_warnings' => array_values(array_unique($integrityWarnings)),
            'usage_30d' => [
                'context_queries' => $this->usage->sumForWorkspace($workspace->getId(), $since, 'query'),
                'ingestion_units' => $this->usage->sumForWorkspace($workspace->getId(), $since, 'ingestion_unit'),
            ],
        ];
    }

    public function configureWorkspace(WorkspaceEntity $workspace, bool $enabled): RagWorkspaceConnectionEntity
    {
        $connection = $this->connections->findForWorkspace($workspace->getId(), RagProvider::PINECONE);
        if ($connection === null) {
            $region = strtolower((string) (env('PINECONE_REGION') ?: 'eu'));
            $connection = new RagWorkspaceConnectionEntity(
                $workspace,
                RagProvider::PINECONE,
                in_array($region, ['eu', 'us'], true) ? $region : 'eu',
            );
            $this->connections->add($connection);
        }
        $connection->configure($enabled, array_replace([
            'context_api' => true,
            // Deliberately false until the workspace has completed the V2
            // effective-access pilot and its owner explicitly enables it.
            'sharepoint_effective_access_v2' => false,
        ], $connection->getFeatureFlags()));
        $this->entityManager->flush();

        return $connection;
    }

    /** @return array{globally_authorized:bool,platform_operational:bool,workspace_enabled:bool,effective_access_approved:bool,status:string} */
    public function workspaceActivationStatus(WorkspaceEntity $workspace): array
    {
        $connection = $this->connections->findForWorkspace($workspace->getId(), RagProvider::PINECONE);

        return [
            'globally_authorized' => $this->references->globallyEnabled(),
            'platform_operational' => $this->platformStatus()['ready'],
            'workspace_enabled' => $connection?->isEnabled() ?? false,
            'effective_access_approved' => (bool) ($connection?->getFeatureFlags()['sharepoint_effective_access_v2'] ?? false),
            'status' => $connection?->getStatus()->value ?? 'not_configured',
            // platform_operational above is the local configuration only; this
            // is what the workspace itself lives: a degraded connection hides
            // AX BRAIN even when every platform check is green.
            'connection_healthy' => $connection !== null && $this->isHealthy($connection),
            'error_label' => $connection === null ? null : $this->errorLabel($connection),
            'last_failure_at' => $connection === null || $this->isHealthy($connection)
                ? null
                : $connection->getUpdatedAt()->format(DATE_ATOM),
        ];
    }

    /** @return list<array{key:string,label:string,ready:bool,detail:string}> */
    private function operationChecks(): array
    {
        $development = in_array(strtolower(trim((string) env('ENVIRONMENT', 'production'))), ['dev', 'development', 'local', 'test', 'testing'], true);
        $models = array_values(array_filter(array_map('trim', explode(',', (string) env('INTERNAL_KNOWLEDGE_MODELS', '')))));
        $scanner = trim((string) env('MICROSOFT_IMPORT_SCANNER_COMMAND', ''));
        $scannerReady = $scanner !== '' && is_file($scanner);
        $scheduler = $this->scheduler?->status();

        return [
            [
                'key' => 'allowed_models',
                'label' => __('Models allowed to read documents'),
                'ready' => $models !== [] || $development,
                'detail' => match (true) {
                    $models !== [] => sprintf(__('%d allowed'), count($models)),
                    $development => __('Empty: every model is allowed in development only'),
                    default => __('Empty: no model may read documents, AX BRAIN stays silent'),
                },
            ],
            [
                'key' => 'scanner',
                'label' => __('Import antivirus'),
                'ready' => $scannerReady,
                'detail' => $scannerReady ? __('Configured') : __('Missing: no SharePoint file can be imported'),
            ],
            [
                'key' => 'scheduler',
                'label' => __('Scheduler (cron)'),
                'ready' => $scheduler === null || $scheduler['health'] === 'healthy',
                'detail' => $scheduler === null || $scheduler['health'] === 'healthy'
                    ? __('Runs every minute')
                    : __('Not running: sources are no longer synchronized'),
            ],
            [
                'key' => 'plugin',
                'label' => __('AX BRAIN plugin'),
                'ready' => class_exists(\Avatawork\AxBrain\SearchWorkspaceKnowledge::class),
                'detail' => class_exists(\Avatawork\AxBrain\SearchWorkspaceKnowledge::class)
                    ? __('Installed')
                    : __('Missing: the chat has no knowledge tool'),
            ],
        ];
    }

    private function isHealthy(RagWorkspaceConnectionEntity $connection): bool
    {
        return !in_array($connection->getStatus(), [RagConnectionStatus::DEGRADED, RagConnectionStatus::REVOKED], true)
            && $connection->getCircuitState() !== \Rag\Domain\ValueObjects\RagCircuitState::OPEN;
    }

    /** What an administrator can act on, never the provider's own message. */
    private function errorLabel(RagWorkspaceConnectionEntity $connection): ?string
    {
        $code = $connection->getErrorCode();
        if ($code === null || $this->isHealthy($connection)) {
            return null;
        }

        return match ($code) {
            'PINECONE_PERMISSION_DENIED' => __('Pinecone refused the request: check the key’s rights and the plan quota.'),
            'PINECONE_CREDENTIAL_INVALID', 'PINECONE_CREDENTIAL_UNAVAILABLE' => __('Pinecone rejected the API key.'),
            'PINECONE_TIMEOUT' => __('Pinecone didn’t answer in time.'),
            'PINECONE_THROTTLED' => __('Pinecone is limiting the request rate.'),
            'PINECONE_UNAVAILABLE' => __('Pinecone is temporarily unavailable.'),
            'PINECONE_QUOTA_REACHED' => __('The Pinecone quota is reached.'),
            'PINECONE_PLAN_REQUIRED' => __('The Pinecone plan doesn’t allow this operation.'),
            default => sprintf(__('The document service returned an error (%s).'), $code),
        };
    }

    public function approveEffectiveAccess(WorkspaceEntity $workspace, bool $approved): RagWorkspaceConnectionEntity
    {
        $connection = $this->connections->findForWorkspace($workspace->getId(), RagProvider::PINECONE);
        if ($connection === null) {
            $connection = $this->configureWorkspace($workspace, false);
        }
        $connection->setFeatureFlag('sharepoint_effective_access_v2', $approved);
        $this->entityManager->flush();

        return $connection;
    }

    public function findDocument(WorkspaceEntity $workspace, Id $documentId): ?RagRemoteDocumentEntity
    {
        return $this->documents->findForWorkspaceAndId($workspace->getId(), $documentId);
    }

    public function removeDocument(RagRemoteDocumentEntity $document): void
    {
        $this->ingestion->remove($document->getProvenance());
    }

    public function findLocalSharePointSource(
        WorkspaceEntity $workspace,
        Id $provenanceId,
    ): ?SharePointDocumentProvenanceEntity {
        return $this->provenance->findForWorkspaceAndId($workspace->getId(), $provenanceId);
    }

    public function canIngestForWorkspace(WorkspaceEntity $workspace): bool
    {
        $connection = $this->connections->findForWorkspace($workspace->getId(), RagProvider::PINECONE);

        return $this->references->globallyEnabled() && $connection !== null && $connection->isEnabled();
    }

    public function reingestLocalSharePointSource(
        SharePointDocumentProvenanceEntity $record,
    ): ?RagRemoteDocumentEntity {
        return $this->reingestion->ingest($record);
    }

    /** @return array<string,mixed> */
    private function documentStatus(WorkspaceEntity $workspace, RagRemoteDocumentEntity $document): array
    {
        $url = $document->getProvenance()->getWebUrl();
        $path = parse_url($url, PHP_URL_PATH);
        $title = is_string($path) ? rawurldecode(basename($path)) : '';
        if ($title === '' || $title === '.' || $title === '/') {
            $title = 'Source SharePoint autorisee';
        }
        $base = '/workspaces/' . rawurlencode((string) $workspace->getId());

        return [
            'id' => (string) $document->getId(),
            'title' => $title,
            'source_url' => $url,
            'status' => $document->getStatus()->value,
            'version' => $document->getVersion(),
            'acl_version' => $document->getAclVersion(),
            'classification' => $document->getClassification()->value,
            'error_code' => $document->getErrorCode(),
            'imported_at' => $document->getImportedAt()->format(DATE_ATOM),
            'synced_at' => $document->getSyncedAt()?->format(DATE_ATOM),
            'updated_at' => $document->getUpdatedAt()->format(DATE_ATOM),
            // A failed RAG upload must be retried from Avatawork's validated
            // local copy. It must never silently turn into a new Graph import.
            'reindex_url' => $base . '/rag/sharepoint-provenances/'
                . rawurlencode((string) $document->getProvenance()->getId()) . '/ingest',
            'remove_url' => $base . '/rag/documents/' . rawurlencode((string) $document->getId()),
        ];
    }
}
