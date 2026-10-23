<?php

declare(strict_types=1);

namespace WorkFolder\Domain\ValueObjects;

enum WorkFolderType: string
{
    case CLIENT = 'client';
    case PROJECT = 'project';
    /** A business unit (BU): it stays at the top and holds clients and folders (trou n°7). */
    case BUSINESS_UNIT = 'business_unit';
}
