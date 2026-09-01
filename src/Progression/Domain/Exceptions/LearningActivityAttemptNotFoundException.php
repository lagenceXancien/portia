<?php

declare(strict_types=1);

namespace Progression\Domain\Exceptions;

use RuntimeException;
use Shared\Domain\ValueObjects\Id;

class LearningActivityAttemptNotFoundException extends RuntimeException
{
    public function __construct(Id $id)
    {
        parent::__construct('Learning activity attempt not found: ' . (string) $id);
    }
}
