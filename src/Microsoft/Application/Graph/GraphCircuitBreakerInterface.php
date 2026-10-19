<?php

declare(strict_types=1);

namespace Microsoft\Application\Graph;

interface GraphCircuitBreakerInterface
{
    public function assertClosed(GraphSecurityContext $context): void;

    public function recordSuccess(GraphSecurityContext $context): void;

    public function recordFailure(GraphSecurityContext $context): void;
}
