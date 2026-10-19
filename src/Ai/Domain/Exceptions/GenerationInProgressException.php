<?php

declare(strict_types=1);

namespace Ai\Domain\Exceptions;

use RuntimeException;

final class GenerationInProgressException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('A response is already being generated for this conversation.');
    }
}
