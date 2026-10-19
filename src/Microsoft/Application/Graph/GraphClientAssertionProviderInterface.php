<?php

declare(strict_types=1);

namespace Microsoft\Application\Graph;

use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;

interface GraphClientAssertionProviderInterface
{
    public function assertionFor(
        GraphAccessMode $mode,
        MicrosoftTenantId $tenantId,
        MicrosoftClientId $clientId,
        string $audience,
    ): string;
}
