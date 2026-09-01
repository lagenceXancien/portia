<?php

declare(strict_types=1);

namespace WorkFolder\Domain\Exceptions;

use RuntimeException;
use Shared\Domain\ValueObjects\Id;

class WorkFolderLinkNotFoundException extends RuntimeException
{
    public function __construct(Id $id)
    {
        parent::__construct(sprintf('Work folder link %s was not found.', $id));
    }
}
