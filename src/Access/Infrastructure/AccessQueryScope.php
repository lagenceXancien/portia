<?php

declare(strict_types=1);

namespace Access\Infrastructure;

use Access\Domain\Services\FolderVisibilityGateInterface;
use Access\Domain\ValueObjects\ResourceType;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role as PlatformRole;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Produces a bounded SQL-level access scope for lists, search and RAG. The
 * returned IDs are selected before ORM hydration, including grants inherited
 * through the folder closure table; callers never load then discard private
 * rows.
 */
final class AccessQueryScope
{
    /** @var array<string,array{table:string,owner:string,folder:?string}> */
    private const MAP = [
        'work_folder' => ['table' => 'work_folder', 'owner' => 'owner_user_id', 'folder' => 'id'],
        'library_item' => ['table' => 'library_item', 'owner' => 'user_id', 'folder' => 'work_folder_id'],
        'assistant' => ['table' => 'assistant', 'owner' => 'user_id', 'folder' => null],
        'preset' => ['table' => 'preset', 'owner' => 'user_id', 'folder' => null],
        'visual_studio_project' => [
            'table' => 'visual_studio_project',
            'owner' => 'user_id',
            'folder' => 'work_folder_id',
        ],
        'voice' => ['table' => 'voice', 'owner' => 'user_id', 'folder' => null],
        'data_unit' => ['table' => 'data_unit', 'owner' => 'user_id', 'folder' => null],
        'client_presentation' => ['table' => 'client_presentation', 'owner' => 'user_id', 'folder' => 'folder_id'],
    ];

    public function __construct(
        private Connection $connection,
        private ?FolderVisibilityGateInterface $visibility = null,
    ) {
    }

    /** @return list<Id> */
    public function ids(
        ResourceType $type,
        UserEntity $user,
        WorkspaceEntity $workspace,
        bool $trashedOnly = false,
    ): array {
        $type = $type->canonical();
        $map = self::MAP[$type->value] ?? throw new \DomainException('Unsupported access query scope.');
        $table = $map['table'];
        if (!$this->connection->createSchemaManager()->tablesExist([$table])) {
            return [];
        }

        $conditions = ['resource.' . $map['owner'] . ' = :user'];
        $folderColumn = null;
        $conditions[] = "EXISTS (
            SELECT 1 FROM resource_access_grant direct_grant
            WHERE direct_grant.workspace_id = :workspace
              AND direct_grant.resource_type = :resource_type
              AND direct_grant.resource_id = resource.id
              AND ((direct_grant.principal_type = 'user' AND direct_grant.principal_id = :user)
                OR (direct_grant.principal_type = 'workspace' AND direct_grant.principal_id = :workspace))
        )";

        if ($map['folder'] !== null) {
            $folderColumn = 'resource.' . $map['folder'];
            $conditions[] = "EXISTS (
                SELECT 1
                FROM work_folder_closure inherited_closure
                INNER JOIN resource_access_grant inherited_grant
                  ON inherited_grant.resource_type = 'work_folder'
                 AND inherited_grant.resource_id = inherited_closure.ancestor_folder_id
                 AND inherited_grant.workspace_id = :workspace
                WHERE inherited_closure.workspace_id = :workspace
                  AND inherited_closure.descendant_folder_id = $folderColumn
                  AND ((inherited_grant.principal_type = 'user' AND inherited_grant.principal_id = :user)
                    OR (inherited_grant.principal_type = 'workspace' AND inherited_grant.principal_id = :workspace))
            )";
            $conditions[] = "EXISTS (
                SELECT 1
                FROM work_folder_closure owner_closure
                INNER JOIN work_folder ancestor_folder
                  ON ancestor_folder.id = owner_closure.ancestor_folder_id
                WHERE owner_closure.workspace_id = :workspace
                  AND owner_closure.descendant_folder_id = $folderColumn
                  AND ancestor_folder.owner_user_id = :user
            )";
        }

        if ($user->getRole() === PlatformRole::ADMIN) {
            $conditions = ['1 = 1'];
        } elseif ($trashedOnly) {
            $conditions = ['resource.' . $map['owner'] . ' = :user'];
        }

        $deleted = $this->connection->createSchemaManager()
            ->listTableColumns($table);
        $notDeleted = isset($deleted['deleted_at'])
            ? ($trashedOnly ? ' AND resource.deleted_at IS NOT NULL' : ' AND resource.deleted_at IS NULL')
            : ($trashedOnly ? ' AND 1 = 0' : '');
        if ($folderColumn !== null && !$trashedOnly) {
            $notDeleted .= " AND NOT EXISTS (
                SELECT 1
                FROM work_folder_closure trash_closure
                INNER JOIN work_folder trashed_ancestor
                  ON trashed_ancestor.id = trash_closure.ancestor_folder_id
                WHERE trash_closure.workspace_id = :workspace
                  AND trash_closure.descendant_folder_id = $folderColumn
                  AND trashed_ancestor.deleted_at IS NOT NULL
            )";
        }
        // Folders bound to SharePoint that this person cannot open there, and everything
        // below them, leave the lists (AX Brain and SharePoint, lot 4). Admins keep the override.
        $hidden = $folderColumn !== null && !$trashedOnly && $user->getRole() !== PlatformRole::ADMIN
            ? ($this->visibility?->hiddenFolderIds($user, $workspace) ?? [])
            : [];
        if ($hidden !== []) {
            $notDeleted .= " AND NOT EXISTS (
                SELECT 1
                FROM work_folder_closure hidden_closure
                WHERE hidden_closure.workspace_id = :workspace
                  AND hidden_closure.descendant_folder_id = $folderColumn
                  AND hidden_closure.ancestor_folder_id IN (:hidden)
            )";
        }
        $system = match ($type) {
            ResourceType::ASSISTANT,
            ResourceType::VOICE,
            ResourceType::DATA_UNIT => ' OR (resource.workspace_id IS NULL'
                . ' AND resource.user_id IS NULL AND resource.visibility != 0)',
            ResourceType::PRESET => " OR (resource.workspace_id IS NULL AND resource.scope = 'system')",
            default => '',
        };
        $rows = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT resource.id FROM ' . $table . ' resource '
            . 'WHERE ((resource.workspace_id = :workspace AND (' . implode(' OR ', $conditions) . '))'
            . $system . ')'
            . $notDeleted,
            [
                'workspace' => $workspace->getId()->getValue()->getBytes(),
                'user' => $user->getId()->getValue()->getBytes(),
                'resource_type' => $type->value,
                'hidden' => array_map(static fn (Id $id): string => $id->getValue()->getBytes(), $hidden),
            ],
            [
                'workspace' => ParameterType::BINARY,
                'user' => ParameterType::BINARY,
                'resource_type' => ParameterType::STRING,
                'hidden' => ArrayParameterType::BINARY,
            ],
        );

        $ids = [];
        foreach ($rows as $bytes) {
            $bytes = is_resource($bytes) ? stream_get_contents($bytes) : $bytes;
            if (is_string($bytes) && strlen($bytes) === 16) {
                $ids[] = new Id(Uuid::fromBytes($bytes)->toString());
            }
        }

        return $ids;
    }
}
