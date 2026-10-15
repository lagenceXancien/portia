<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * The interface (MCP App) a tool asks its host to show with its result: a
 * "ui://" resource on the tool's server.
 *
 * This app does not render those interfaces, so a tool that declares one
 * tends to describe its result as already shown to the user. Knowing about
 * it lets the model be told otherwise.
 */
#[ORM\Embeddable]
class UiResourceUri implements JsonSerializable
{
    #[ORM\Column(type: Types::STRING, name: 'ui_resource_uri', length: 512, nullable: true)]
    public readonly ?string $value;

    /**
     * @throws InvalidValueException
     */
    public function __construct(?string $value = null)
    {
        $value = $value === null ? null : trim($value);

        if ($value === null || $value === '') {
            $this->value = null;
            return;
        }

        if (strlen($value) > 512) {
            throw new InvalidValueException(
                'An interface address must be at most 512 characters.'
            );
        }

        if (!preg_match('#^ui://[^\s\x00-\x1F\x7F]+$#i', $value)) {
            throw new InvalidValueException(
                'An interface address must be a ui:// resource.'
            );
        }

        $this->value = $value;
    }

    public function isDeclared(): bool
    {
        return $this->value !== null;
    }

    #[Override]
    public function jsonSerialize(): ?string
    {
        return $this->value;
    }
}
