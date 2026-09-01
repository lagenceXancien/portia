<?php

declare(strict_types=1);

namespace Chatbot\Domain\ValueObjects;

use JsonSerializable;
use Override;

enum MessageStatus: string implements JsonSerializable
{
    case IN_PROGRESS = 'in_progress';
    case COMPLETED = 'completed';
    case INCOMPLETE = 'incomplete';

    #[Override]
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
