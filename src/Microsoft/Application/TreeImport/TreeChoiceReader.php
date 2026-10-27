<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use InvalidArgumentException;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/**
 * Reads the owner's choice from the request body: `levels` is a list of
 * types, `overrides` maps a folder id to a type or to "ignore".
 */
final class TreeChoiceReader
{
    /**
     * @param array<string, mixed> $data
     * @throws InvalidArgumentException when a rule names something that is not a type
     */
    public function read(array $data): TreeChoice
    {
        $levels = [];
        foreach (is_array($data['levels'] ?? null) ? $data['levels'] : [] as $level) {
            $levels[] = $this->type($level) ?? throw new InvalidArgumentException(
                'Each level is a team, a client or a project.',
            );
        }
        $overrides = [];
        foreach (is_array($data['overrides'] ?? null) ? $data['overrides'] : [] as $itemId => $choice) {
            if ($choice === TreeChoice::IGNORE) {
                $overrides[(string) $itemId] = TreeChoice::IGNORE;
                continue;
            }
            $overrides[(string) $itemId] = $this->type($choice) ?? throw new InvalidArgumentException(
                'An exception on a folder is a team, a client, a project, or "ignore".',
            );
        }

        return new TreeChoice($levels, $overrides);
    }

    /**
     * @SuppressWarnings(PHPMD.StaticAccess) an enum is looked up by its value
     */
    private function type(mixed $raw): ?WorkFolderType
    {
        return is_string($raw) ? WorkFolderType::tryFrom(strtolower(trim($raw))) : null;
    }
}
