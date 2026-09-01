<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use File\Domain\Entities\AbstractFileEntity;
use JsonSerializable;
use Override;

class Chunk implements JsonSerializable
{
    private array $attributes = [];
    public readonly Token|Call|CallResult|AbstractLibraryItemEntity|AbstractFileEntity|ReasoningToken|GenerationPhase $data;

    public function __construct(
        string|Token|Call|CallResult|AbstractLibraryItemEntity|AbstractFileEntity|ReasoningToken|GenerationPhase $value = ''
    ) {
        $this->data = is_string($value) ? new Token($value) : $value;
    }

    #[Override]
    public function jsonSerialize(): mixed
    {
        return [
            'data' => $this->data instanceof GenerationPhase
                ? $this->data->jsonSerialize()
                : $this->data,
            'attributes' => $this->attributes,
        ];
    }

    public function withAttribute(string $key, mixed $value): static
    {
        $obj = clone $this;
        $obj->attributes[$key] = $value;
        return $obj;
    }
}
