<?php

declare(strict_types=1);

namespace WorkFolder\Domain\Exceptions;

use RuntimeException;
use Shared\Domain\ValueObjects\Id;

class WorkFolderContactNotFoundException extends RuntimeException
{
    public function __construct(Id $id)
    {
        parent::__construct('Work folder contact not found: ' . (string) $id);
    }
}
