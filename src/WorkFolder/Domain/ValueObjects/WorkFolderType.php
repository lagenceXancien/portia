<?php

declare(strict_types=1);

namespace WorkFolder\Domain\ValueObjects;

enum WorkFolderType: string
{
    case CLIENT = 'client';
    case PROJECT = 'project';
    /** A team (a « BU » at L'Agence X, renamed per workspace): it stays at the top and holds clients and folders (trou n°7). */
    case TEAM = 'team';
}
