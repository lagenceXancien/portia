<?php

declare(strict_types=1);

namespace Mcp\Domain\Exceptions;

use Exception;
use Throwable;

class ToolNotFoundException extends Exception
{
    public function __construct(
        public readonly string $key,
        int $code = 0,
        ?Throwable $previous = null
    ) {
        parent::__construct(
            sprintf("Tool <%s> doesn't exist!", $key),
            $code,
            $previous
        );
    }
}
