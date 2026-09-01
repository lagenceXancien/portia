<?php

declare(strict_types=1);

namespace WorkFolder\Domain\Exceptions;

use RuntimeException;
use Shared\Domain\ValueObjects\Id;

class WorkFolderTaskNotFoundException extends RuntimeException
{
    public function __construct(Id $id)
    {
        parent::__construct(sprintf('Work folder task "%s" was not found.', (string) $id));
    }
}
