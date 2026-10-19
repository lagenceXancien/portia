<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools\Media;

use File\Domain\Entities\AbstractFileEntity;

/**
 * One entry in {@see ConversationMediaCatalogue}: a stored file, the short
 * reference the model addresses it by, and enough context to tell it apart
 * from the others in the list.
 */
final class MediaReference
{
    public function __construct(
        public readonly string $id,
        public readonly string $ref,
        public readonly AbstractFileEntity $file,
        public readonly bool $fromUser,
        public readonly ?string $description,
        public readonly ?int $width = null,
        public readonly ?int $height = null,
        public readonly ?string $name = null,
    ) {}

    /**
     * How the entry reads in the catalogue. Provenance first, because that is
     * what the user's "the one you made" or "the photo I sent" refers to.
     */
    public function label(): string
    {
        $subject = $this->description
            ?? $this->name
            ?? ($this->fromUser ? 'an attachment' : 'a generated image');

        $label = $this->fromUser
            ? 'attached by the user: "' . $subject . '"'
            : 'you generated it: "' . $subject . '"';

        if ($this->width && $this->height) {
            $label .= ' (' . $this->width . 'x' . $this->height . ')';
        }

        return $label;
    }
}
