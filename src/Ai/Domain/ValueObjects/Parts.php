<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects;

use Ai\Domain\ValueObjects\Parts\PartCollection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;

#[ORM\Embeddable]
class Parts implements JsonSerializable
{
    #[ORM\Column(type: Types::JSON, name: 'parts', nullable: true)]
    public readonly ?array $data;

    public function __construct(?PartCollection $collection = null)
    {
        $this->data = !$collection || $collection->isEmpty() ? null : $collection->toArray();
    }

    public function toCollection(): PartCollection
    {
        return PartCollection::fromArray($this->data);
    }

    #[Override]
    public function jsonSerialize(): ?array
    {
        return $this->data;
    }
}
