<?php

declare(strict_types=1);

namespace WorkFolder\Domain\ValueObjects;

/**
 * Where a folder may sit (trou n°7): a team stays at the top; a client
 * sits at the top or in a team; a project or subfolder goes anywhere.
 */
final class WorkFolderPlacement
{
    public function allows(WorkFolderType $type, ?WorkFolderType $parent): bool
    {
        return match ($type) {
            WorkFolderType::TEAM => $parent === null,
            WorkFolderType::CLIENT => $parent === null || $parent === WorkFolderType::TEAM,
            WorkFolderType::PROJECT => true,
        };
    }
}
