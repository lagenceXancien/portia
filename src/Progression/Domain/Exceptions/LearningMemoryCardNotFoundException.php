<?php

declare(strict_types=1);

namespace Progression\Domain\Exceptions;

use RuntimeException;
use Shared\Domain\ValueObjects\Id;

class LearningMemoryCardNotFoundException extends RuntimeException
{
    public function __construct(Id $id)
    {
        parent::__construct('Learning memory card not found: ' . (string) $id);
    }
}
