<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use stdClass;

/**
 * The arguments a tool was called with, kept so its interface can be told
 * what was asked of it.
 */
#[ORM\Embeddable]
class CallArguments implements JsonSerializable
{
    /** @var array<string,mixed> */
    #[ORM\Column(type: Types::JSON, name: 'arguments')]
    public readonly array $value;

    /**
     * @param array<string,mixed> $value
     */
    public function __construct(array $value = [])
    {
        $this->value = $value;
    }

    /** An empty object, never a list, when there are none. */
    #[Override]
    public function jsonSerialize(): array|stdClass
    {
        return $this->value === [] ? new stdClass() : $this->value;
    }
}
