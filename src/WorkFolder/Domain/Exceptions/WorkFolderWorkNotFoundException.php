<?php

declare(strict_types=1);

namespace WorkFolder\Domain\Exceptions;

use RuntimeException;
use Shared\Domain\ValueObjects\Id;

class WorkFolderWorkNotFoundException extends RuntimeException
{
    public function __construct(Id $id)
    {
        parent::__construct(sprintf('Work folder work "%s" was not found.', (string) $id));
    }
}
