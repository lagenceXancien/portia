<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects\Parts;

use InvalidArgumentException;
use Override;

/**
 * The seed turn of a conversation started from a Writer preset.
 *
 * Carries two things that must never travel together:
 *
 * - `$text` — the preset's template with the user's answers filled in. This is
 *   what the model reads, and the user must never see it. Presets are the
 *   product's prompt IP; PresetResource has always withheld `template` for the
 *   same reason.
 * - `$answers` — the questions the wizard asked and what the user picked. This
 *   is what the chat renders in place of the message body.
 *
 * The split is enforced by the part contract itself: `toArray()` feeds the
 * `parts` JSON column and includes the prompt, `jsonSerialize()` feeds
 * MessageResource and does not. Nothing downstream has to remember to redact.
 *
 * Extending TextPart is what carries `$text` to every provider — their history
 * builders all reach for `instanceof TextPart`.
 */
final class PresetPart extends TextPart
{
    /**
     * @param string $text The filled template. Secret.
     * @param array<int, array<string, mixed>> $answers Rows of {name, label, value}
     * @param array<string, mixed> $preset {id, title, image, color}
     */
    public function __construct(
        string $text,
        public readonly array $answers = [],
        public readonly array $preset = [],
    ) {
        parent::__construct($text);
    }

    #[Override]
    public function getType(): string
    {
        return 'preset';
    }

    #[Override]
    public static function fromArray(array $data): static
    {
        if (($data['type'] ?? '') !== 'preset') {
            throw new InvalidArgumentException('Invalid preset part data');
        }

        return new self(
            (string) ($data['text'] ?? ''),
            is_array($data['answers'] ?? null) ? $data['answers'] : [],
            is_array($data['preset'] ?? null) ? $data['preset'] : [],
        );
    }

    /**
     * Persisted shape. Includes the prompt.
     */
    #[Override]
    public function toArray(): array
    {
        return [
            'type' => 'preset',
            'text' => $this->text,
            'answers' => $this->answers,
            'preset' => $this->preset,
        ];
    }

    /**
     * Public shape. No `text` key — this is the redaction the whole feature
     * rests on, so it must stay a subtraction from toArray() rather than a
     * separate list of keys that could drift back into sync.
     */
    #[Override]
    public function jsonSerialize(): array
    {
        $data = $this->toArray();
        unset($data['text']);

        return $data;
    }

    /**
     * What the user sees standing in for this message's text: the preset's name
     * and the answers they gave. Used by PartCollection::toPlainText(), which is
     * what feeds MessageResource['content'], the conversation titler and the
     * chat_history tool.
     */
    public function getSummaryText(): string
    {
        $lines = [];

        if (!empty($this->preset['title'])) {
            $lines[] = (string) $this->preset['title'];
        }

        foreach ($this->answers as $row) {
            $lines[] = ($row['label'] ?? '') . ': ' . ($row['value'] ?? '');
        }

        return implode("\n", $lines);
    }
}
