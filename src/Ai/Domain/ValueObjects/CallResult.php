<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects;

use JsonSerializable;
use Override;

class CallResult implements JsonSerializable
{
    public readonly string $name;

    public readonly array $params;

    public readonly string $result;

    public function __construct(string $name, mixed $params, string $result)
    {
        $this->name = $name;
        $this->params = is_array($params) ? $params : [];
        $this->result = $result;
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'name' => $this->name,
            'params' => $this->params,
            'result' => $this->result,
        ];
    }
}
