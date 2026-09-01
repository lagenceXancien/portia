<?php

declare(strict_types=1);

namespace WorkFolder\Domain\ValueObjects;

enum WorkFolderType: string
{
    case CLIENT = 'client';
    case PROJECT = 'project';
}
