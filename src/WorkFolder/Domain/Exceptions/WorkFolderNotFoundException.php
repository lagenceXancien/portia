<?php

declare(strict_types=1);

namespace WorkFolder\Domain\Exceptions;

use RuntimeException;
use Shared\Domain\ValueObjects\Id;

class WorkFolderNotFoundException extends RuntimeException
{
    public function __construct(Id $id)
    {
        parent::__construct(sprintf('Work folder %s was not found.', $id));
    }
}
