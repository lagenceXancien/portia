<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects\Parts;

use JsonSerializable;

interface MessagePartInterface extends JsonSerializable
{
    public function getType(): string;

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): static;

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array;
}
