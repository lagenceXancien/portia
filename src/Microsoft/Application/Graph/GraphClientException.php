<?php

declare(strict_types=1);

namespace Microsoft\Application\Graph;

use RuntimeException;
use Throwable;

class GraphClientException extends RuntimeException
{
    public function __construct(
        public readonly string $publicCode,
        string $publicMessage,
        public readonly ?int $httpStatus = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($publicMessage, 0, $previous);
    }
}
