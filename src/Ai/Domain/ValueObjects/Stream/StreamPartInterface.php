<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects\Stream;

use JsonSerializable;

interface StreamPartInterface extends JsonSerializable
{
    public function getType(): string;

    /**
     * @return array<string, mixed>
     */
    public function getAttributes(): array;

    public function withAttribute(string $key, mixed $value): static;
}
