<?php

declare(strict_types=1);

namespace ClientPresentation\Domain\Exceptions;

use RuntimeException;
use Shared\Domain\ValueObjects\Id;

class ClientPresentationNotFoundException extends RuntimeException
{
    public function __construct(Id|string $id)
    {
        parent::__construct(sprintf('Client presentation <%s> was not found.', (string) $id));
    }
}
