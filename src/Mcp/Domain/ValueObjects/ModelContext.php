<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * What a tool's interface last asked the model to know
 * (ui/update-model-context): content blocks and/or structured content, each
 * update replacing the one before.
 *
 * Written by third-party code running in the user's browser, so it reaches
 * the model only fenced as untrusted data, never as an instruction.
 */
#[ORM\Embeddable]
class ModelContext implements JsonSerializable
{
    public const MAX_BYTES = 16384;

    /** @var array{content?:list<mixed>,structuredContent?:array<string,mixed>}|null */
    #[ORM\Column(type: Types::JSON, name: 'model_context', nullable: true)]
    public readonly ?array $value;

    /**
     * @param array<mixed,mixed>|null $value
     * @throws InvalidValueException
     */
    public function __construct(?array $value = null)
    {
        if ($value === null) {
            $this->value = null;
            return;
        }

        $context = [];
        $content = $value['content'] ?? null;
        $structured = $value['structuredContent'] ?? null;

        if ($content !== null) {
            if (!is_array($content) || !array_is_list($content)) {
                throw new InvalidValueException('Context content must be a list of content blocks.');
            }

            $context['content'] = $content;
        }

        if ($structured !== null) {
            if (!is_array($structured) || ($structured !== [] && array_is_list($structured))) {
                throw new InvalidValueException('Structured context must be an object.');
            }

            $context['structuredContent'] = $structured;
        }

        if (strlen((string) json_encode($context)) > self::MAX_BYTES) {
            throw new InvalidValueException('Context from an interface must be at most 16 KB.');
        }

        $this->value = $context === [] ? null : $context;
    }

    public function isEmpty(): bool
    {
        return $this->value === null;
    }

    /** @return array<string,mixed>|null */
    #[Override]
    public function jsonSerialize(): ?array
    {
        return $this->value;
    }
}
