<?php

declare(strict_types=1);

namespace Mcp\Domain\Exceptions;

use Exception;
use Shared\Domain\ValueObjects\Id;
use Throwable;

class ConnectionNotFoundException extends Exception
{
    public function __construct(
        public readonly Id $id,
        int $code = 0,
        ?Throwable $previous = null
    ) {
        parent::__construct(
            sprintf(
                "Connection with id <%s> doesn't exist!",
                $id->getValue()
            ),
            $code,
            $previous
        );
    }
}
