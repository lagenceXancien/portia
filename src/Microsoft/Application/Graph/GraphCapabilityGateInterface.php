<?php

declare(strict_types=1);

namespace Microsoft\Application\Graph;

interface GraphCapabilityGateInterface
{
    public function assertAllowed(GraphSecurityContext $context, GraphCapability $capability): void;
}
