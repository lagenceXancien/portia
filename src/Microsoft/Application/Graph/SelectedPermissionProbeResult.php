<?php

declare(strict_types=1);

namespace Microsoft\Application\Graph;

final readonly class SelectedPermissionProbeResult
{
    public function __construct(
        public string $status,
        public string $reason,
        public string $correlationId,
    ) {
    }
}
