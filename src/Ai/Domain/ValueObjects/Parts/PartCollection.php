<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects\Parts;

use InvalidArgumentException;
use JsonSerializable;
use Override;

final class PartCollection implements JsonSerializable
{
    /** @var MessagePartInterface[] */
    private array $parts;

    /**
     * @param MessagePartInterface[] $parts
     */
    public function __construct(array $parts = [])
    {
        $this->parts = $parts;
    }

    /**
     * @param array<int, array<string, mixed>>|null $data
     */
    public static function fromArray(?array $data): self
    {
        if ($data === null || $data === []) {
            return new self();
        }

        $parts = [];
        foreach ($data as $row) {
            if (!is_array($row) || !isset($row['type'])) {
                continue;
            }

            $parts[] = self::hydratePart($row);
        }

        return new self($parts);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function hydratePart(array $row): MessagePartInterface
    {
        return match ($row['type']) {
            'text' => TextPart::fromArray($row),
            'preset' => PresetPart::fromArray($row),
            'reasoning', 'thinking' => ReasoningPart::fromArray($row),
            'tool', 'tool_call' => ToolPart::fromArray($row),
            'file', 'library_item' => FilePart::fromArray($row),
            'source', 'citation' => SourcePart::fromArray($row),
            'error' => ErrorPart::fromArray($row),
            default => throw new InvalidArgumentException(
                'Unknown message part type: ' . $row['type']
            ),
        };
    }

    /**
     * @return MessagePartInterface[]
     */
    public function all(): array
    {
        return $this->parts;
    }

    public function isEmpty(): bool
    {
        return empty($this->parts);
    }

    public function append(MessagePartInterface $part): self
    {
        $clone = clone $this;
        $clone->parts[] = $part;
        return $clone;
    }

    public function replaceLast(MessagePartInterface $part): self
    {
        $clone = clone $this;
        if (empty($clone->parts)) {
            $clone->parts[] = $part;
            return $clone;
        }

        $clone->parts[count($clone->parts) - 1] = $part;
        return $clone;
    }

    public function last(): ?MessagePartInterface
    {
        if (empty($this->parts)) {
            return null;
        }

        return $this->parts[count($this->parts) - 1];
    }

    public function findToolById(string $id): ?ToolPart
    {
        foreach ($this->parts as $part) {
            if ($part instanceof ToolPart && $part->id === $id) {
                return $part;
            }
        }

        return null;
    }

    public function replaceToolById(string $id, ToolPart $tool): self
    {
        $all = $this->parts;
        foreach ($all as $i => $part) {
            if ($part instanceof ToolPart && $part->id === $id) {
                $all[$i] = $tool;
                return new self($all);
            }
        }

        return $this;
    }

    /**
     * The text a human should see for this message.
     *
     * A PresetPart contributes its answers summary, never its prompt. That is
     * what keeps the preset template out of MessageEntity::getText() and so out
     * of MessageResource['content'], the conversation titler and the
     * chat_history tool. Use toModelText() for the text the model reads.
     */
    public function toPlainText(): ?string
    {
        return $this->collectText(false);
    }

    /**
     * The text the model should read. Identical to toPlainText() except that a
     * PresetPart yields its filled template.
     */
    public function toModelText(): ?string
    {
        return $this->collectText(true);
    }

    private function collectText(bool $forModel): ?string
    {
        $chunks = [];
        foreach ($this->parts as $part) {
            if ($part instanceof PresetPart) {
                $text = $forModel ? $part->text : $part->getSummaryText();
            } elseif ($part instanceof TextPart) {
                $text = $part->text;
            } else {
                continue;
            }

            if ($text !== '') {
                $chunks[] = $text;
            }
        }

        if (empty($chunks)) {
            return null;
        }

        return implode('', $chunks);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function toArray(): array
    {
        return array_map(fn(MessagePartInterface $p) => $p->toArray(), $this->parts);
    }

    /**
     * The public shape, which is not the stored shape: each part decides what
     * it exposes. PresetPart uses this to withhold its prompt.
     */
    #[Override]
    public function jsonSerialize(): array
    {
        return array_map(
            fn(MessagePartInterface $p) => $p->jsonSerialize(),
            $this->parts
        );
    }
}
