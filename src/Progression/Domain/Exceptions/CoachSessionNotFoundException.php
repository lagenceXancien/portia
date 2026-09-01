<?php

declare(strict_types=1);

namespace Progression\Domain\Exceptions;

use RuntimeException;
use Shared\Domain\ValueObjects\Id;

class CoachSessionNotFoundException extends RuntimeException
{
    public function __construct(Id $id)
    {
        parent::__construct('Coach session not found: ' . (string) $id);
    }
}
