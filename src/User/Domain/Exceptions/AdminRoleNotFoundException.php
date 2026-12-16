<?php

declare(strict_types=1);

namespace User\Domain\Exceptions;

use Exception;
use Shared\Domain\ValueObjects\Id;
use Throwable;

class AdminRoleNotFoundException extends Exception
{
    public function __construct(
        public readonly Id|string $key,
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            sprintf('Admin role <%s> does not exist.', $key instanceof Id ? $key->getValue() : $key),
            $code,
            $previous,
        );
    }
}
