<?php

declare(strict_types=1);

namespace WorkFolder\Domain\ValueObjects;

/**
 * Where a folder may sit (trou n°7): a business unit stays at the top; a client
 * sits at the top or in a business unit; a project or subfolder goes anywhere.
 */
final class WorkFolderPlacement
{
    public function allows(WorkFolderType $type, ?WorkFolderType $parent): bool
    {
        return match ($type) {
            WorkFolderType::BUSINESS_UNIT => $parent === null,
            WorkFolderType::CLIENT => $parent === null || $parent === WorkFolderType::BUSINESS_UNIT,
            WorkFolderType::PROJECT => true,
        };
    }
}
