<?php

declare(strict_types=1);

namespace WorkFolder\Domain\ValueObjects;

enum WorkFolderTaskStatus: string
{
    case TODO = 'todo';
    case IN_PROGRESS = 'in_progress';
    case WAITING = 'waiting';
    case DONE = 'done';
    case CANCELLED = 'cancelled';
}
