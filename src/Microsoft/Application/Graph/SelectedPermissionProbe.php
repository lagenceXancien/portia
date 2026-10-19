<?php

declare(strict_types=1);

namespace Microsoft\Application\Graph;

use Microsoft\Domain\Entities\MicrosoftSelectedGrantEntity;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use Throwable;

final class SelectedPermissionProbe
{
    public function __construct(private GraphClientInterface $graph)
    {
    }

    public function probe(
        GraphSecurityContext $context,
        MicrosoftSelectedGrantEntity $grant,
    ): SelectedPermissionProbeResult {
        if (
            !$grant->getWorkspace()->getId()->equals($context->workspaceId)
            || !$grant->getConnection()->getId()->equals($context->connectionId)
            || !$grant->getConnection()->getTenantId()->equals($context->tenantId)
            || !$grant->getClientId()->equals($context->clientId)
            || $grant->getMode() !== $context->mode
        ) {
            throw new GraphClientException('GRAPH_GRANT_UNAVAILABLE', 'Microsoft permission grant is unavailable.');
        }
        if ($grant->getRequiredRole() === SelectedGrantRole::WRITE) {
            return $this->probeControlledWrite($context, $grant);
        }

        try {
            $response = $this->graph->request(
                $context,
                GraphCapability::HEALTH,
                new GraphRequest(
                    'GET',
                    '/v1.0/sites/' . rawurlencode($grant->getSiteId()) . '?$select=id',
                ),
            );
            $grant->recordProbe(SelectedGrantRole::READ);
            return new SelectedPermissionProbeResult('healthy', 'read_verified', $response->correlationId);
        } catch (GraphClientException $error) {
            return $this->failure($grant, $error);
        }
    }

    /**
     * A delegated write grant cannot be proved by a read request. The probe creates
     * an empty, randomly named folder then removes it immediately. It never touches
     * customer content and the caller must obtain an explicit operator confirmation.
     */
    private function probeControlledWrite(
        GraphSecurityContext $context,
        MicrosoftSelectedGrantEntity $grant,
    ): SelectedPermissionProbeResult {
        $probeName = '.avatawork-write-probe-' . bin2hex(random_bytes(8));
        $correlationId = '';
        $itemId = null;
        $stage = 'resolve_root';

        try {
            // The documented SharePoint create-folder endpoint requires the parent
            // drive item id. Resolve the default library root explicitly instead of
            // relying on the /drive/root/children alias used by personal OneDrive.
            $root = $this->graph->request(
                $context,
                GraphCapability::WRITE,
                new GraphRequest(
                    'GET',
                    '/v1.0/sites/' . rawurlencode($grant->getSiteId()) . '/drive/root?$select=id',
                ),
            );
            $correlationId = $root->correlationId;
            $rootItemId = $root->json()['id'] ?? null;
            if (!is_string($rootItemId) || $rootItemId === '') {
                throw new GraphClientException(
                    'GRAPH_RESPONSE_INVALID',
                    'Microsoft Graph returned an invalid response.',
                );
            }

            $stage = 'create_probe';
            $created = $this->graph->request(
                $context,
                GraphCapability::WRITE,
                new GraphRequest(
                    'POST',
                    '/v1.0/sites/' . rawurlencode($grant->getSiteId())
                        . '/drive/items/' . rawurlencode($rootItemId) . '/children',
                    json_encode([
                        'name' => $probeName,
                        'folder' => (object) [],
                        '@microsoft.graph.conflictBehavior' => 'fail',
                    ], JSON_THROW_ON_ERROR),
                    ['Content-Type' => 'application/json'],
                    'write-probe-' . bin2hex(random_bytes(8)),
                ),
            );
            $correlationId = $created->correlationId;
            $itemId = $created->json()['id'] ?? null;
            if (!is_string($itemId) || $itemId === '') {
                throw new GraphClientException(
                    'GRAPH_RESPONSE_INVALID',
                    'Microsoft Graph returned an invalid response.',
                );
            }

            $stage = 'delete_probe';
            $deleted = $this->graph->request(
                $context,
                GraphCapability::WRITE,
                new GraphRequest(
                    'DELETE',
                    '/v1.0/sites/' . rawurlencode($grant->getSiteId()) . '/drive/items/' . rawurlencode($itemId),
                ),
            );
            $grant->recordProbe(SelectedGrantRole::WRITE);

            return new SelectedPermissionProbeResult(
                'healthy',
                'write_verified',
                $deleted->correlationId ?: $correlationId,
            );
        } catch (GraphClientException $error) {
            if ($itemId !== null) {
                $grant->recordProbe(null);
                return new SelectedPermissionProbeResult('degraded', 'write_probe_cleanup_required', $correlationId);
            }

            return $this->failure($grant, $error, $stage);
        } catch (Throwable) {
            $grant->recordProbe(null);
            return new SelectedPermissionProbeResult('degraded', 'write_probe_failed', $correlationId);
        }
    }

    private function failure(
        MicrosoftSelectedGrantEntity $grant,
        GraphClientException $error,
        ?string $writeStage = null,
    ): SelectedPermissionProbeResult {
        $grant->recordProbe(null);
        $reason = match ($error->publicCode) {
            'GRAPH_FORBIDDEN', 'GRAPH_PERMISSION_DENIED',
                => $grant->getRequiredRole() === SelectedGrantRole::WRITE
                    ? match ($writeStage) {
                        'resolve_root' => 'write_root_permission_denied',
                        'create_probe' => 'write_create_permission_denied',
                        default => 'write_permission_denied',
                    }
                    : 'grant_not_effective',
            'GRAPH_UNAUTHORIZED', 'GRAPH_AUTH_REQUIRED'
                => $grant->getRequiredRole() === SelectedGrantRole::WRITE
                    ? 'write_reauthentication_required'
                    : 'grant_not_effective',
            'GRAPH_NOT_FOUND'
                => $grant->getRequiredRole() === SelectedGrantRole::WRITE
                    ? 'write_target_unavailable'
                    : 'grant_not_effective',
            'GRAPH_THROTTLED' => 'throttled',
            default => 'probe_failed',
        };

        return new SelectedPermissionProbeResult('degraded', $reason, '');
    }
}
