<?php

declare(strict_types=1);

namespace Ai\Domain\Exceptions;

use RuntimeException;

final class GenerationCancelledException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The client disconnected before generation completed.');
    }
}
