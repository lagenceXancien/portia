<?php

declare(strict_types=1);

namespace Import\Infrastructure\Adapters\ChatGpt;

use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * What an import of exported conversations would do for a workspace: one
 * row per file found, with what would be kept, dropped or refused. The dry
 * run prints it; the real run packages the importable rows.
 */
final class ChatGptImportPlan
{
    public const NEW = 'new';
    public const ALREADY_IMPORTED = 'already imported';
    public const INVALID = 'invalid';

    /** @param list<ChatGptImportPlanRow> $rows */
    public function __construct(
        public readonly WorkspaceEntity $workspace,
        public readonly UserEntity $user,
        public readonly array $rows,
    ) {
    }

    /** @return list<ChatGptImportPlanRow> */
    public function importable(): array
    {
        return array_values(array_filter(
            $this->rows,
            static fn (ChatGptImportPlanRow $row): bool => $row->status === self::NEW,
        ));
    }
}
