<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Graph;

use RuntimeException;

final class GraphTransportException extends RuntimeException
{
    public function __construct(public readonly bool $requestMayHaveBeenAccepted = false)
    {
        parent::__construct('Microsoft Graph transport failed.');
    }
}
