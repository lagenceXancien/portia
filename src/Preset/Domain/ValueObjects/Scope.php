<?php

declare(strict_types=1);

namespace Preset\Domain\ValueObjects;

use JsonSerializable;
use Override;

enum Scope: string implements JsonSerializable
{
    case SYSTEM = 'system';
    case USER = 'user';
    case WORKSPACE = 'workspace';

    #[Override]
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
