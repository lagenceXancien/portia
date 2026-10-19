<?php

declare(strict_types=1);

namespace Microsoft\Application\Graph;

use Microsoft\Application\Security\SensitiveTokenLease;

interface GraphAccessTokenProviderInterface
{
    public function tokenFor(GraphSecurityContext $context): SensitiveTokenLease;

    public function invalidate(GraphSecurityContext $context): void;
}
