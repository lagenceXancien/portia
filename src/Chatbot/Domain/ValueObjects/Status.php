<?php

declare(strict_types=1);

namespace Chatbot\Domain\ValueObjects;

use JsonSerializable;
use Override;

enum Status: int implements JsonSerializable
{
    case INACTIVE = 0;
    case ACTIVE = 1;

    case ONLINE = 2;
    case AWAY = 3;

    #[Override]
    public function jsonSerialize(): int
    {
        return $this->value;
    }
}
