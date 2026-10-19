<?php

declare(strict_types=1);

namespace Rag\Application\Services;

use Rag\Application\Contracts\RagProviderCredentialProviderInterface;
use Rag\Domain\Repositories\RagWorkspaceConnectionRepositoryInterface;
use Rag\Domain\ValueObjects\RagCircuitState;
use Rag\Domain\ValueObjects\RagConnectionStatus;
use Rag\Domain\ValueObjects\RagProvider;
use Throwable;
use Workspace\Domain\Entities\WorkspaceEntity;

final readonly class RagPlatformReadinessService
{
    public function __construct(
        private RagProviderCredentialProviderInterface $credentials,
        private OpaqueRagReferenceService $references,
        private RagWorkspaceConnectionRepositoryInterface $connections,
    ) {
    }

    /** @return array{ready:bool,reason:string,checks:array<string,bool>} */
    public function platform(): array
    {
        try {
            $credential = $this->credentials->keyFingerprint() !== '';
        } catch (Throwable) {
            $credential = false;
        }
        $checks = [
            'credential' => $credential,
            'reference_key' => $this->references->hasReferenceKey(),
            // This is Avatawork's supported protocol version, not a secret an
            // administrator should have to discover or enter manually.
            'api_version' => trim((string) (env('PINECONE_API_VERSION') ?: '2026-04')) === '2026-04',
            'region' => strtolower(trim((string) (env('PINECONE_REGION') ?: 'eu'))) === 'eu',
            'environment_cutoff' => $this->references->environmentEnabled(),
            'operator_cutoff' => $this->references->operatorEnabled(),
        ];

        return [
            'ready' => !in_array(false, $checks, true),
            'reason' => !in_array(false, $checks, true) ? 'RAG_PLATFORM_READY' : 'RAG_PLATFORM_CONFIGURATION_REQUIRED',
            'checks' => $checks,
        ];
    }

    /** @return array{ready:bool,reason:string,checks:array<string,bool>} */
    public function workspace(WorkspaceEntity $workspace, bool $requireEffectiveAccess = false): array
    {
        $status = $this->platform();
        if (!$status['ready']) {
            return $status;
        }
        $connection = $this->connections->findForWorkspace($workspace->getId(), RagProvider::PINECONE);
        $checks = $status['checks'] + [
            'workspace_enabled' => $connection !== null && $connection->isEnabled(),
            // A saved key is not proof that the provider accepted it. Once a
            // real request reports a bounded failure, stop intake immediately
            // instead of presenting the workspace as merely "preparing".
            'connection_healthy' => $connection !== null && !in_array(
                $connection->getStatus(),
                [RagConnectionStatus::DEGRADED, RagConnectionStatus::REVOKED],
                true,
            ),
            'context_api' => $connection !== null && ($connection->getFeatureFlags()['context_api'] ?? false),
            'effective_access' => !$requireEffectiveAccess
                || $connection !== null && ($connection->getFeatureFlags()['sharepoint_effective_access_v2'] ?? false),
            'circuit' => $connection === null || $connection->getCircuitState() !== RagCircuitState::OPEN,
        ];
        $ready = !in_array(false, $checks, true);

        return [
            'ready' => $ready,
            'reason' => $ready ? 'RAG_WORKSPACE_READY' : 'RAG_WORKSPACE_CONFIGURATION_REQUIRED',
            'checks' => $checks,
        ];
    }
}
