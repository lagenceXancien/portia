<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects\Parts;

use InvalidArgumentException;
use Override;

final class ReasoningPart implements MessagePartInterface
{
    /**
     * @param array<int, array{title: ?string, text: string}> $sections
     */
    public function __construct(
        public readonly array $sections = [],
        public readonly string $text = '',
    ) {
    }

    #[Override]
    public function getType(): string
    {
        return 'reasoning';
    }

    #[Override]
    public static function fromArray(array $data): static
    {
        if (($data['type'] ?? '') !== 'reasoning' && ($data['type'] ?? '') !== 'thinking') {
            throw new InvalidArgumentException('Invalid reasoning part data');
        }

        $sections = [];
        foreach ($data['sections'] ?? [] as $section) {
            $sections[] = [
                'title' => $section['title'] ?? null,
                'text' => (string) ($section['text'] ?? ''),
            ];
        }

        $text = (string) ($data['text'] ?? $data['content'] ?? '');

        if (empty($sections) && $text !== '') {
            $sections[] = ['title' => null, 'text' => $text];
        }

        return new self($sections, $text);
    }

    #[Override]
    public function toArray(): array
    {
        return [
            'type' => 'reasoning',
            'sections' => $this->sections,
            'text' => $this->text,
        ];
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function latestSectionTitle(): ?string
    {
        if (empty($this->sections)) {
            return null;
        }

        $last = $this->sections[count($this->sections) - 1];

        return $last['title'] ?? null;
    }
}
