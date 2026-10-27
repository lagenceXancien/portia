<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use InvalidArgumentException;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/**
 * What the owner chose on the screen: what each level of the tree is
 * (team, client, project; the last rule holds for everything deeper), the
 * folders that are an exception to their level, and the branches to leave
 * out, like « Archives ».
 */
final class TreeChoice
{
    public const IGNORE = 'ignore';

    /**
     * @param list<WorkFolderType> $levels The type of the first level, the second, and so on
     * @param array<string, WorkFolderType|string> $overrides By SharePoint item id: a type, or self::IGNORE
     */
    public function __construct(
        public readonly array $levels,
        public readonly array $overrides = [],
    ) {
        if ($levels === []) {
            throw new InvalidArgumentException('At least one level rule is needed.');
        }
    }

    public function isIgnored(SharePointFolder $folder): bool
    {
        return ($this->overrides[$folder->itemId] ?? null) === self::IGNORE;
    }

    /** The type of a folder: its exception when it has one, else the rule of its level. */
    public function typeOf(SharePointFolder $folder, int $level): WorkFolderType
    {
        $override = $this->overrides[$folder->itemId] ?? null;
        if ($override instanceof WorkFolderType) {
            return $override;
        }

        return $this->levels[min($level, count($this->levels)) - 1];
    }
}
