<?php

declare(strict_types=1);

namespace Access\Domain\ValueObjects;

enum ResourceType: string
{
    case WORK_FOLDER = 'work_folder';
    case AGENT_MISSION = 'agent_mission';
    case LIBRARY_ITEM = 'library_item';
    case ASSISTANT = 'assistant';
    case PRESET = 'preset';
    case VISUAL_STUDIO_PROJECT = 'visual_studio_project';
    case VOICE = 'voice';
    case SOURCE = 'source';
    case DATA_UNIT = 'data_unit';
    case CLIENT_PRESENTATION = 'client_presentation';

    public function canonical(): self
    {
        return $this === self::SOURCE ? self::DATA_UNIT : $this;
    }
}
