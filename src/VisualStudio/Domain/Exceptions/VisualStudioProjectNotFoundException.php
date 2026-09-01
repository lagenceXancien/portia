<?php

declare(strict_types=1);

namespace VisualStudio\Domain\Exceptions;

use RuntimeException;
use Shared\Domain\ValueObjects\Id;

class VisualStudioProjectNotFoundException extends RuntimeException
{
    public function __construct(Id $id)
    {
        parent::__construct('Canva introuvable : ' . (string) $id);
    }
}
