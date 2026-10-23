<?php

declare(strict_types=1);

namespace WorkFolder\Domain\ValueObjects;

enum WorkFolderType: string
{
    case CLIENT = 'client';
    case PROJECT = 'project';
    /** A business unit (BU): it stays at the top and holds clients and folders (trou n°7). */
    case BUSINESS_UNIT = 'business_unit';

    /**
     * Where a folder of this type may sit. A BU stays at the top; a client sits at
     * the top or in a BU; a project or subfolder goes anywhere.
     */
    public function canSitUnder(?self $parent): bool
    {
        return match ($this) {
            self::BUSINESS_UNIT => $parent === null,
            self::CLIENT => $parent === null || $parent === self::BUSINESS_UNIT,
            self::PROJECT => true,
        };
    }
}
