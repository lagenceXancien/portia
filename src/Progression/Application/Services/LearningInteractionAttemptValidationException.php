<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use InvalidArgumentException;

final class LearningInteractionAttemptValidationException extends InvalidArgumentException
{
    public function __construct(
        private string $reason,
        private string $field,
        private string $publicMessage
    ) {
        parent::__construct($publicMessage);
    }

    public function reason(): string
    {
        return $this->reason;
    }

    public function field(): string
    {
        return $this->field;
    }

    public function publicMessage(): string
    {
        return $this->publicMessage;
    }
}
