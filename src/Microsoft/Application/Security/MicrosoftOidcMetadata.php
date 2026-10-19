<?php

declare(strict_types=1);

namespace Microsoft\Application\Security;

final readonly class MicrosoftOidcMetadata
{
    /** @param array<string,mixed> $jwks */
    public function __construct(
        public string $issuerTemplate,
        public array $jwks,
    ) {
    }
}
