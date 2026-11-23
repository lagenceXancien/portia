<?php

declare(strict_types=1);

namespace WorkFolder\Domain\ValueObjects;

enum WorkFolderItemType: string
{
    case NOTE = 'note';
    case ARTIFACT = 'artifact';
}
