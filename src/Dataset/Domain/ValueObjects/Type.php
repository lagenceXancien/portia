<?php

declare(strict_types=1);

namespace Dataset\Domain\ValueObjects;

use JsonSerializable;
use Override;

enum Type: string implements JsonSerializable
{
    case FILE = 'file';
    case LINK = 'link';

    #[Override]
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
