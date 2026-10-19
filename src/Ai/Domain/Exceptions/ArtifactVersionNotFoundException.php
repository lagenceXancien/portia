<?php

declare(strict_types=1);

namespace Ai\Domain\Exceptions;

use Exception;
use Throwable;

class ArtifactVersionNotFoundException extends Exception
{
    public function __construct(
        public readonly int $version,
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            sprintf("Version %d of this artifact doesn't exist!", $version),
            $code,
            $previous
        );
    }
}
