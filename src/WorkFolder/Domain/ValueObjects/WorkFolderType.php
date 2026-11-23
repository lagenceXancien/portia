<?php

declare(strict_types=1);

namespace WorkFolder\Domain\ValueObjects;

enum WorkFolderType: string
{
    /** A Projet at the top or in a team, and every folder inside one (lot 1 of « Projets », 18/11: no client any more). */
    case PROJECT = 'project';
    /** A team: it stays at the top and holds Projets (trou n°7). */
    case TEAM = 'team';
}
