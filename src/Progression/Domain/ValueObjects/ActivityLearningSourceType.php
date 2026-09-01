<?php

declare(strict_types=1);

namespace Progression\Domain\ValueObjects;

enum ActivityLearningSourceType: string
{
    case AI_CONVERSATION = 'ai_conversation';
    case TASK = 'task';
    case NOTE = 'note';
    case PROJECT = 'project';
    case MESSAGE = 'message';
    case DOCUMENT = 'document';
    case WORK_FOLDER = 'work_folder';
}
