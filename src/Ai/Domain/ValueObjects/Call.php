<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects;

use JsonSerializable;
use Override;

class Call implements JsonSerializable
{
    public readonly string $name;

    public readonly array $params;

    public function __construct(string $name, mixed $params = [])
    {
        $this->name = $name;
        $this->params = is_array($params) ? $params : [];
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'name' => $this->name,
            'params' => $this->params,
        ];
    }
}
