<?php

declare(strict_types=1);

namespace Mcp\Domain\Exceptions;

use Exception;
use Shared\Domain\ValueObjects\Id;
use Throwable;

class ConnectorNotFoundException extends Exception
{
    public function __construct(
        public readonly Id $id,
        int $code = 0,
        ?Throwable $previous = null
    ) {
        parent::__construct(
            sprintf(
                "Connector with id <%s> doesn't exist!",
                $id->getValue()
            ),
            $code,
            $previous
        );
    }
}
