<?php

declare(strict_types=1);

namespace Progression\Domain\Exceptions;

use RuntimeException;
use Shared\Domain\ValueObjects\Id;

class LearningMasterySnapshotNotFoundException extends RuntimeException
{
    public function __construct(Id $id)
    {
        parent::__construct('Learning mastery snapshot not found: ' . (string) $id);
    }
}
