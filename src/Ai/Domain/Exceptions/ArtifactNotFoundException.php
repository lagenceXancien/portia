<?php

declare(strict_types=1);

namespace Ai\Domain\Exceptions;

use Exception;
use Throwable;

class ArtifactNotFoundException extends Exception
{
    public function __construct(
        public readonly string $identifier,
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            sprintf(
                "Artifact with identifier <%s> doesn't exists!",
                $identifier
            ),
            $code,
            $previous
        );
    }
}
