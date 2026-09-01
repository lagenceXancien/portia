<?php

declare(strict_types=1);

namespace Publication\Domain\ValueObjects;

enum ContentFormat: string
{
    case MARKDOWN = 'markdown';
    case EDITORJS = 'editorjs';
}
