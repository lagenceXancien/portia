<?php

declare(strict_types=1);

namespace Rag\Application\Services;

use Microsoft\Domain\Repositories\DelegatedCredentialRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointSourceScopeRepositoryInterface;
use Microsoft\Application\SharePoint\SharePointSourceStatusService;
use Cron\Application\Services\SchedulerHealthProbe;
use Rag\Domain\Repositories\RagAssistantBindingRepositoryInterface;
use Rag\Domain\Repositories\RagWorkspaceConnectionRepositoryInterface;
use Rag\Domain\Repositories\RagRemoteDocumentRepositoryInterface;
use Rag\Application\Security\SharePointEffectiveAccessService;
use Rag\Domain\ValueObjects\RagAssistantStatus;
use Rag\Domain\ValueObjects\RagCircuitState;
use Rag\Domain\ValueObjects\RagConnectionStatus;
use Rag\Domain\ValueObjects\RagProvider;
use Workspace\Domain\Entities\WorkspaceEntity;
use User\Domain\Entities\UserEntity;

/**
 * The single, safe decision point used by the chat and the public capability
 * endpoint. It deliberately returns presentation-safe reasons only.
 */
final readonly class WorkspaceKnowledgeAvailabilityService
{
    public function __construct(
        private RagWorkspaceConnectionRepositoryInterface $connections,
        private RagAssistantBindingRepositoryInterface $assistants,
        private RagRemoteDocumentRepositoryInterface $documents,
        private MicrosoftTenantConnectionRepositoryInterface $microsoftConnections,
        private MicrosoftWorkspaceIdentityRepositoryInterface $identities,
        private DelegatedCredentialRepositoryInterface $credentials,
        private SharePointSourceScopeRepositoryInterface $sources,
        private SharePointSourceStatusService $sourceStatus,
        private RagPlatformReadinessService $platform,
        private SchedulerHealthProbe $scheduler,
        private SharePointEffectiveAccessService $effectiveAccess,
        private WorkspaceKnowledgePolicyService $policy,
    ) {
    }

    /**
     * @return array{
     *   status:string,
     *   reason:string,
     *   workspace_name:string,
     *   source_count:int,
     *   ready_document_count:int,
     *   action:?string,
     *   personal_action:?string,
     *   stages:array{microsoft:string,service:string,documents:string,user_access:string}
     * }
     */
    public function status(UserEntity $user, WorkspaceEntity $workspace): array
    {
        if (!$workspace->hasUser($user)) {
            return [
                'status' => 'forbidden',
                'reason' => 'WORKSPACE_ACCESS_FORBIDDEN',
                'workspace_name' => '',
                'source_count' => 0,
                'ready_document_count' => 0,
                'action' => null,
                'personal_action' => null,
                'stages' => ['microsoft' => 'not_available', 'service' => 'forbidden', 'documents' => 'none', 'user_access' => 'not_available'],
            ];
        }
        $name = $workspace->getName()->value;
        $sourceCount = 0;
        $readyDocumentCount = 0;
        $authorizedDocumentCount = 0;
        $authorizedBindings = [];
        $isOwner = $workspace->getOwner()->getId()->equals($user->getId());
        $sourcesPreparing = false;
        $sourcesInterrupted = false;
        $sources = $this->sources->listForWorkspace($workspace->getId());
        foreach ($sources as $source) {
            $sourceCount++;
            $snapshot = $this->sourceStatus->snapshot($source);
            $readyDocumentCount += $snapshot['progress']['ready'];
            $sourcesPreparing = $sourcesPreparing || $snapshot['state'] === 'preparing' || $snapshot['is_syncing'];
            $sourcesInterrupted = $sourcesInterrupted || $snapshot['state'] === 'interrupted';
        }

        $documentsStage = match (true) {
            $readyDocumentCount > 0 => 'ready',
            $sourceCount === 0 => 'none',
            $sourcesInterrupted => 'interrupted',
            $sourcesPreparing => 'preparing',
            default => 'selected',
        };

        $tenantConnection = null;
        foreach ($this->microsoftConnections->listForWorkspace($workspace->getId()) as $candidate) {
            if ($candidate->isActive()) {
                $tenantConnection = $candidate;
                break;
            }
        }
        $microsoftStage = $tenantConnection === null ? 'not_configured' : 'ready';
        $identity = $tenantConnection === null
            ? null
            : $this->identities->findForWorkspaceConnectionAndUser($workspace->getId(), $tenantConnection, $user);
        $clientId = $tenantConnection?->getDelegatedClientId();
        $credential = $tenantConnection === null || $identity === null || !$identity->isActive() || $clientId === null
            ? null
            : $this->credentials->findForWorkspaceIdentityAndApplication(
                $workspace->getId(),
                $tenantConnection,
                $identity,
                $clientId,
            );
        $userAccessStage = match (true) {
            $tenantConnection === null => 'not_available',
            $identity === null || !$identity->isActive() => 'link_required',
            $credential === null || !$credential->isUsable() => 'reconnect_required',
            default => 'checking',
        };
        $serviceStage = 'configuration_required';
        $personalAction = null;
        $base = static function (
            string $status,
            string $reason,
            ?string $action = null,
        ) use (
            $name,
            $sourceCount,
            &$authorizedDocumentCount,
            &$authorizedBindings,
            $isOwner,
            $microsoftStage,
            &$serviceStage,
            &$documentsStage,
            &$userAccessStage,
            &$personalAction,
        ): array {
            return [
            'status' => $status,
            'reason' => $reason,
            'workspace_name' => $name,
            'source_count' => $isOwner ? $sourceCount : count($authorizedBindings),
            'ready_document_count' => $authorizedDocumentCount,
            'action' => $action,
            'personal_action' => $personalAction,
            'stages' => [
                'microsoft' => $microsoftStage,
                'service' => $serviceStage,
                'documents' => $documentsStage,
                'user_access' => $userAccessStage,
            ],
        ];
        };
        $policyReason = $this->policy->workspaceReason($workspace);
        if ($policyReason !== null) {
            $serviceStage = $policyReason === 'WORKSPACE_KNOWLEDGE_NOT_INCLUDED' ? 'not_included' : 'disabled';
            return $base('disabled', $policyReason);
        }

        $connection = $this->connections->findForWorkspace($workspace->getId(), RagProvider::PINECONE);
        if ($connection === null || !$connection->isEnabled()) {
            $serviceStage = 'activation_required';
            if ($sourceCount > 0 && $readyDocumentCount === 0) { $documentsStage = 'selected'; }
            $action = $workspace->getOwner()->getId()->equals($user->getId()) ? 'activate_knowledge' : 'contact_owner';
            return $base('action_required', 'WORKSPACE_KNOWLEDGE_DISABLED', $action);
        }
        if (!($connection->getFeatureFlags()['context_api'] ?? false)) {
            $serviceStage = 'configuration_required';
            if ($sourceCount > 0 && $readyDocumentCount === 0) { $documentsStage = 'selected'; }
            return $base('action_required', 'KNOWLEDGE_SERVICE_CONFIGURATION_REQUIRED', 'contact_platform_admin');
        }
        if (!($connection->getFeatureFlags()['sharepoint_effective_access_v2'] ?? false)) {
            $serviceStage = 'security_review';
            if ($sourceCount > 0 && $readyDocumentCount === 0) { $documentsStage = 'selected'; }
            return $base('action_required', 'SHAREPOINT_EFFECTIVE_ACCESS_APPROVAL_REQUIRED', 'contact_platform_admin');
        }
        // Personal consent can progress while the knowledge service recovers.
        // Keep the service status/reason intact and expose this independent
        // action only after plan, activation and security approval gates.
        if ($tenantConnection !== null && $clientId !== null) {
            $personalAction = match ($userAccessStage) {
                'link_required' => 'link_microsoft',
                'reconnect_required' => 'reconnect_microsoft',
                default => null,
            };
        }
        if ($connection->getCircuitState() === RagCircuitState::OPEN
            || $connection->getStatus() === RagConnectionStatus::DEGRADED) {
            $serviceStage = 'unavailable';
            return $base('unavailable', 'KNOWLEDGE_TEMPORARILY_UNAVAILABLE');
        }
        if (!$this->platform->workspace($workspace, true)['ready']) {
            $serviceStage = 'configuration_required';
            if ($sourceCount > 0 && $readyDocumentCount === 0) { $documentsStage = 'selected'; }
            return $base('action_required', 'KNOWLEDGE_SERVICE_CONFIGURATION_REQUIRED', 'contact_platform_admin');
        }
        // Searching ready documents needs no scheduler. A single long cron
        // pass (a slow antivirus scan) used to hide AX BRAIN from the chat.
        if ($readyDocumentCount === 0 && $this->scheduler->status()['health'] !== 'healthy') {
            $serviceStage = 'unavailable';
            return $base('unavailable', 'AUTOMATIC_PROCESSING_UNAVAILABLE');
        }
        if ($connection->getStatus() !== RagConnectionStatus::READY) {
            $serviceStage = 'preparing';
            return $base('preparing', 'KNOWLEDGE_PREPARING');
        }
        $serviceStage = 'ready';
        if ($tenantConnection === null) {
            $action = $workspace->getOwner()->getId()->equals($user->getId()) ? 'configure_microsoft' : 'contact_owner';
            return $base('action_required', 'MICROSOFT_WORKSPACE_CONNECTION_REQUIRED', $action);
        }
        if ($identity === null || !$identity->isActive()) {
            return $base('action_required', 'MICROSOFT_LINK_REQUIRED', 'link_microsoft');
        }
        if ($credential === null || !$credential->isUsable()) {
            return $base('action_required', 'MICROSOFT_RECONNECT_REQUIRED', 'reconnect_microsoft');
        }
        if ($readyDocumentCount === 0) {
            $action = $workspace->getOwner()->getId()->equals($user->getId()) ? 'review_sources' : 'contact_owner';
            return $base(
                $sourcesPreparing ? 'preparing' : 'action_required',
                $sourcesPreparing ? 'KNOWLEDGE_PREPARING' : 'KNOWLEDGE_SOURCE_REQUIRED',
                $action,
            );
        }

        $assistant = $this->assistants->findForWorkspace($workspace->getId());
        if ($assistant === null || $assistant->getStatus() === RagAssistantStatus::INITIALIZING) {
            $serviceStage = 'preparing';
            return $base('preparing', 'KNOWLEDGE_PREPARING');
        }
        if ($assistant->getStatus() !== RagAssistantStatus::READY) {
            $serviceStage = 'unavailable';
            return $base('unavailable', 'KNOWLEDGE_TEMPORARILY_UNAVAILABLE');
        }

        $readyDocuments = $this->documents->findReadyForWorkspace($workspace->getId(), 1001);
        if (count($readyDocuments) > 1000) {
            $serviceStage = 'capacity_required';
            return $base('action_required', 'KNOWLEDGE_CORPUS_LIMIT_EXCEEDED', 'contact_platform_admin');
        }
        $accessPending = false;
        // Same window and same rule as search itself (KnowledgeEligibility).
        $decisions = $this->effectiveAccess->currentDecisions(
            $user,
            $workspace,
            $readyDocuments,
            SharePointEffectiveAccessService::SEARCH_ELIGIBILITY_SECONDS,
        );
        $searchableBindings = KnowledgeEligibility::searchableBindings($sources);
        foreach ($readyDocuments as $document) {
            if (!KnowledgeEligibility::isSearchable($document, $workspace, $assistant, $searchableBindings)) {
                continue;
            }
            $decision = $decisions[(string) $document->getId()] ?? null;
            if ($decision === \Rag\Domain\ValueObjects\SharePointAccessDecision::ALLOW) {
                $authorizedDocumentCount++;
                $authorizedBindings[(string) $document->getBinding()->getId()] = true;
            } elseif ($decision !== \Rag\Domain\ValueObjects\SharePointAccessDecision::DENY) {
                $accessPending = true;
            }
        }
        if ($authorizedDocumentCount === 0) {
            $documentsStage = $accessPending ? 'preparing' : 'none';
            $userAccessStage = $accessPending ? 'checking' : 'denied';
            return $accessPending
                ? $base('preparing', 'SHAREPOINT_ACCESS_CHECK_IN_PROGRESS')
                : $base('action_required', 'KNOWLEDGE_SOURCE_ACCESS_REQUIRED', 'contact_owner');
        }

        $userAccessStage = 'ready';
        return $base('ready', 'KNOWLEDGE_READY');
    }

    /**
     * Names of the ready documents this person may open, by the same rule as
     * search. Only for the model's guidance: never a document they can't read.
     *
     * @return list<string>
     */
    public function readableTitles(UserEntity $user, WorkspaceEntity $workspace): array
    {
        $assistant = $this->assistants->findForWorkspace($workspace->getId());
        if ($assistant === null || $assistant->getStatus() !== RagAssistantStatus::READY) {
            return [];
        }
        $readyDocuments = $this->documents->findReadyForWorkspace($workspace->getId(), 1001);
        $decisions = $this->effectiveAccess->currentDecisions(
            $user,
            $workspace,
            $readyDocuments,
            SharePointEffectiveAccessService::SEARCH_ELIGIBILITY_SECONDS,
        );
        $searchableBindings = KnowledgeEligibility::searchableBindings($this->sources->listForWorkspace($workspace->getId()));
        $titles = [];
        foreach ($readyDocuments as $document) {
            if (KnowledgeEligibility::isSearchable($document, $workspace, $assistant, $searchableBindings)
                && ($decisions[(string) $document->getId()] ?? null) === \Rag\Domain\ValueObjects\SharePointAccessDecision::ALLOW) {
                $titles[$document->getProvenance()->getSourceName()] = true;
            }
        }

        return array_keys($titles);
    }

    public function isReady(UserEntity $user, WorkspaceEntity $workspace): bool
    {
        return $this->status($user, $workspace)['status'] === 'ready';
    }
}
