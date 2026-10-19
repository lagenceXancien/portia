<?php

declare(strict_types=1);

namespace Preset\Domain\ValueObjects;

use JsonSerializable;
use Override;

enum Type: string implements JsonSerializable
{
    case AUDIO_TRANSCRIPTION = 'audio-transcription';
    case AUDIO_TRANSLATION = 'audio-translation';
    case COMPLETION = 'completion';
    case CHAT_COLLECTION = 'chat-collection';
    case IMAGE_EDITING = 'image-editing';
    case IMAGE_VARIANTION = 'image-variation';
    case IMAGE_GENERATION = 'image-generation';
    case VIDEO_GENERATION = 'video-generation';

    /**
     * Presets the Imagine and Video tools surface as "templates": they carry
     * a preview image, pinnable model params and input requirements, and the
     * end user sees them. Writer presets do none of that.
     */
    public function isTemplate(): bool
    {
        return match ($this) {
            self::IMAGE_GENERATION, self::VIDEO_GENERATION => true,
            default => false,
        };
    }

    /** The model registry `type` a preset of this kind runs on. */
    public function modelType(): ?string
    {
        return match ($this) {
            self::IMAGE_GENERATION => 'image',
            self::VIDEO_GENERATION => 'video',
            self::COMPLETION, self::CHAT_COLLECTION => 'llm',
            default => null,
        };
    }

    /** Un style de Studio : une description de rendu ajoutee a l'invite, image et video. */
    case STYLE = 'style';

    #[Override]
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
