<?php

declare(strict_types=1);

namespace ClientPresentation\Domain\Exceptions;

use RuntimeException;
use Shared\Domain\ValueObjects\Id;

class ClientPresentationRecipientNotFoundException extends RuntimeException
{
    public function __construct(Id|string $id)
    {
        parent::__construct(sprintf('Client presentation recipient <%s> was not found.', (string) $id));
    }
}
