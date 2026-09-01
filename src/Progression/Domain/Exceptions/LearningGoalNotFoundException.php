<?php

declare(strict_types=1);

namespace Progression\Domain\Exceptions;

use RuntimeException;
use Shared\Domain\ValueObjects\Id;

class LearningGoalNotFoundException extends RuntimeException
{
    public function __construct(Id $id)
    {
        parent::__construct('Learning goal not found: ' . (string) $id);
    }
}
