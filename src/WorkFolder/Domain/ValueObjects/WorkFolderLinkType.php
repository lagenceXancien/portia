<?php

declare(strict_types=1);

namespace WorkFolder\Domain\ValueObjects;

use Access\Domain\ValueObjects\ResourceType;

enum WorkFolderLinkType: string
{
    case LIBRARY_ITEM = 'library_item';
    case CONVERSATION = 'conversation';
    case SOURCE = 'source';
    case ASSISTANT = 'assistant';
    case FILE = 'file';
    case PRESET = 'preset';
    case CANVAS = 'canvas';
    case VOICE = 'voice';
    case CLIENT_PRESENTATION = 'client_presentation';

    public function resourceType(): ResourceType
    {
        return match ($this) {
            self::LIBRARY_ITEM,
            self::CONVERSATION => ResourceType::LIBRARY_ITEM,
            self::SOURCE,
            self::FILE => ResourceType::DATA_UNIT,
            self::ASSISTANT => ResourceType::ASSISTANT,
            self::PRESET => ResourceType::PRESET,
            self::CANVAS => ResourceType::VISUAL_STUDIO_PROJECT,
            self::VOICE => ResourceType::VOICE,
            self::CLIENT_PRESENTATION => ResourceType::CLIENT_PRESENTATION,
        };
    }
}
