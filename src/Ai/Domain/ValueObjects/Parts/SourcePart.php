<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects\Parts;

use InvalidArgumentException;
use Override;

final class SourcePart implements MessagePartInterface
{
    public function __construct(
        public readonly string $url,
        public readonly ?string $title = null,
        public readonly ?string $snippet = null,
    ) {
    }

    #[Override]
    public function getType(): string
    {
        return 'source';
    }

    #[Override]
    public static function fromArray(array $data): static
    {
        if (($data['type'] ?? '') !== 'source' && ($data['type'] ?? '') !== 'citation') {
            throw new InvalidArgumentException('Invalid source part data');
        }

        return new self(
            (string) ($data['url'] ?? ''),
            isset($data['title']) ? (string) $data['title'] : null,
            isset($data['snippet']) ? (string) $data['snippet'] : null,
        );
    }

    #[Override]
    public function toArray(): array
    {
        return [
            'type' => 'source',
            'url' => $this->url,
            'title' => $this->title,
            'snippet' => $this->snippet,
        ];
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
