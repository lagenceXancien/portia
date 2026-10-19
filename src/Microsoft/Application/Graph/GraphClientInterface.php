<?php

declare(strict_types=1);

namespace Microsoft\Application\Graph;

interface GraphClientInterface
{
    public function request(
        GraphSecurityContext $context,
        GraphCapability $capability,
        GraphRequest $request,
    ): GraphResponse;

    /** @return list<array<string, mixed>> */
    public function paginate(
        GraphSecurityContext $context,
        GraphCapability $capability,
        GraphRequest $request,
        int $maxPages = 20,
        int $maxItems = 1000,
    ): array;
}
