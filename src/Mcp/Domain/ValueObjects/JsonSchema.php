<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;

/**
 * A JSON Schema a server published for a tool, after sanitising.
 *
 * Embedded with the prefix "input_" for the arguments and "output_" for the
 * structured result, giving input_schema and output_schema.
 */
#[ORM\Embeddable]
class JsonSchema implements JsonSerializable
{
    /** @var array<string,mixed>|null */
    #[ORM\Column(type: Types::JSON, name: 'schema', nullable: true)]
    public readonly ?array $value;

    /**
     * @param array<string,mixed>|null $value
     */
    public function __construct(?array $value = null)
    {
        $this->value = $value;
    }

    /**
     * The schema for a tool's arguments. A tool that declares none takes an
     * empty object, which is also the shape every provider requires.
     *
     * @return array<string,mixed>
     */
    public function orEmptyObject(): array
    {
        return $this->value ?? ['type' => 'object'];
    }

    /** @return array<string,mixed>|null */
    #[Override]
    public function jsonSerialize(): ?array
    {
        return $this->value;
    }
}
