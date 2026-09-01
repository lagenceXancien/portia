<?php

declare(strict_types=1);

namespace Progression\Domain\Exceptions;

use RuntimeException;

class CoachGenerationUnavailableException extends RuntimeException
{
    public function __construct(
        private readonly string $reason
    ) {
        parent::__construct($reason);
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
