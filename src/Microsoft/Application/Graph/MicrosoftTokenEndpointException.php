<?php

declare(strict_types=1);

namespace Microsoft\Application\Graph;

use RuntimeException;

final class MicrosoftTokenEndpointException extends RuntimeException
{
    public function __construct(public readonly string $publicCode)
    {
        parent::__construct('Microsoft authorization is unavailable.');
    }
}
