<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects\Stream;

use JsonSerializable;
use Override;

abstract class AbstractStreamPart implements StreamPartInterface
{
    /** @var array<string, mixed> */
    private array $attributes = [];

    #[Override]
    public function getAttributes(): array
    {
        return $this->attributes;
    }

    #[Override]
    public function withAttribute(string $key, mixed $value): static
    {
        $obj = clone $this;
        $obj->attributes[$key] = $value;
        return $obj;
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return array_merge(
            ['type' => $this->getType()],
            $this->serializePayload(),
            ['attributes' => $this->attributes],
        );
    }

    /**
     * @return array<string, mixed>
     */
    abstract protected function serializePayload(): array;
}
