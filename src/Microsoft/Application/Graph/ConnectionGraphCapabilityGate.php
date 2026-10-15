<?php

declare(strict_types=1);

namespace Microsoft\Application\Graph;

use Microsoft\Domain\Repositories\MicrosoftCapabilityControlRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;

final class ConnectionGraphCapabilityGate implements GraphCapabilityGateInterface
{
    public function __construct(
        private MicrosoftTenantConnectionRepositoryInterface $connections,
        private MicrosoftCapabilityControlRepositoryInterface $controls,
        private bool $globalEnabled = false,
    ) {
    }

    public function assertAllowed(GraphSecurityContext $context, GraphCapability $capability): void
    {
        if (!$this->globalEnabled) {
            throw new GraphClientException('GRAPH_DISABLED', 'Microsoft Graph is disabled.');
        }
        $connection = $this->connections->findForWorkspaceAndId(
            $context->workspaceId,
            $context->connectionId,
        );
        if (
            $connection === null
            || !$connection->isActive()
            || !$connection->getTenantId()->equals($context->tenantId)
        ) {
            throw new GraphClientException('GRAPH_CONNECTION_UNAVAILABLE', 'Microsoft connection is unavailable.');
        }
        $expectedClientId = $context->mode === GraphAccessMode::DELEGATED
            ? $connection->getDelegatedClientId()
            : $connection->getServiceClientId();
        if ($expectedClientId === null || !$expectedClientId->equals($context->clientId)) {
            throw new GraphClientException('GRAPH_APPLICATION_MISMATCH', 'Microsoft application configuration is invalid.');
        }
        if ($context->mode === GraphAccessMode::SERVICE && $capability === GraphCapability::WRITE) {
            throw new GraphClientException('GRAPH_SERVICE_READ_ONLY', 'The Microsoft Service application is read-only.');
        }
        foreach (
            $this->controls->applicable(
                $context->workspaceId,
                $context->tenantId,
                $context->connectionId,
                $capability,
            ) as $control
        ) {
            if (!$control->isEnabled()) {
                throw new GraphClientException('GRAPH_CAPABILITY_DISABLED', 'This Microsoft capability is disabled.');
            }
        }
    }
}
