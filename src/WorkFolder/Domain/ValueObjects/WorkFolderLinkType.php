<?php

declare(strict_types=1);

namespace WorkFolder\Domain\ValueObjects;

enum WorkFolderLinkType: string
{
    case LIBRARY_ITEM = 'library_item';
    case CONVERSATION = 'conversation';
    case SOURCE = 'source';
    case ASSISTANT = 'assistant';
    case FILE = 'file';
}
