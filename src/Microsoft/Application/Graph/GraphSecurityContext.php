<?php

declare(strict_types=1);

namespace Microsoft\Application\Graph;

use DomainException;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Shared\Domain\ValueObjects\Id;

final readonly class GraphSecurityContext
{
    public function __construct(
        public Id $workspaceId,
        public Id $connectionId,
        public MicrosoftTenantId $tenantId,
        public MicrosoftClientId $clientId,
        public GraphAccessMode $mode,
        public string $operationFamily,
        public ?MicrosoftObjectId $identityObjectId = null,
    ) {
        if ($mode === GraphAccessMode::DELEGATED && $identityObjectId === null) {
            throw new DomainException('Delegated Graph access requires an explicit Microsoft identity.');
        }
        if ($mode === GraphAccessMode::SERVICE && $identityObjectId !== null) {
            throw new DomainException('Service Graph access must not impersonate an identity.');
        }
        if (preg_match('/^[a-z][a-z0-9_.-]{0,63}$/', $operationFamily) !== 1) {
            throw new DomainException('Invalid Graph operation family.');
        }
    }

    public function circuitPartition(): string
    {
        return implode(':', [
            hash('sha256', $this->tenantId->value),
            hash('sha256', $this->clientId->value),
            $this->operationFamily,
        ]);
    }
}
