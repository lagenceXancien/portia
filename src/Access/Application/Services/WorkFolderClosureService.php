<?php

declare(strict_types=1);

namespace Access\Application\Services;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class WorkFolderClosureService
{
    public function __construct(private Connection $connection)
    {
    }

    public function transactional(callable $operation): mixed
    {
        return $this->connection->transactional($operation);
    }

    public function register(WorkFolderEntity $folder): void
    {
        $this->connection->transactional(function () use ($folder): void {
            $this->connection->executeStatement(
                'DELETE FROM work_folder_closure WHERE descendant_folder_id = :folder',
                ['folder' => $folder->getId()->getValue()->getBytes()],
                ['folder' => ParameterType::BINARY],
            );

            $depth = 0;
            $ancestor = $folder;
            $seen = [];
            while ($ancestor instanceof WorkFolderEntity) {
                $key = (string) $ancestor->getId();
                if (isset($seen[$key])) {
                    throw new \DomainException('A work folder cannot be its own ancestor.');
                }
                $seen[$key] = true;

                $this->connection->insert('work_folder_closure', [
                    'workspace_id' => $folder->getWorkspace()->getId()->getValue()->getBytes(),
                    'ancestor_folder_id' => $ancestor->getId()->getValue()->getBytes(),
                    'descendant_folder_id' => $folder->getId()->getValue()->getBytes(),
                    'depth' => $depth,
                ], [
                    'workspace_id' => ParameterType::BINARY,
                    'ancestor_folder_id' => ParameterType::BINARY,
                    'descendant_folder_id' => ParameterType::BINARY,
                    'depth' => ParameterType::INTEGER,
                ]);

                $ancestor = $ancestor->getParent();
                $depth++;
            }
        });
    }

    public function rebuildWorkspace(WorkspaceEntity $workspace): int
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, parent_id FROM work_folder WHERE workspace_id = :workspace',
            ['workspace' => $workspace->getId()->getValue()->getBytes()],
            ['workspace' => ParameterType::BINARY],
        );
        $parents = [];
        $binaryIds = [];
        foreach ($rows as $row) {
            $id = bin2hex((string) $row['id']);
            $parents[$id] = $row['parent_id'] === null
                ? null
                : bin2hex((string) $row['parent_id']);
            $binaryIds[$id] = $row['id'];
        }

        return $this->connection->transactional(function () use ($workspace, $parents, $binaryIds): int {
            $this->connection->executeStatement(
                'DELETE FROM work_folder_closure WHERE workspace_id = :workspace',
                ['workspace' => $workspace->getId()->getValue()->getBytes()],
                ['workspace' => ParameterType::BINARY],
            );

            $count = 0;
            foreach ($parents as $descendant => $parent) {
                $ancestor = $descendant;
                $depth = 0;
                $seen = [];
                while ($ancestor !== null && isset($binaryIds[$ancestor])) {
                    if (isset($seen[$ancestor])) {
                        throw new \DomainException('A cycle exists in the work folder hierarchy.');
                    }
                    $seen[$ancestor] = true;
                    $this->connection->insert('work_folder_closure', [
                        'workspace_id' => $workspace->getId()->getValue()->getBytes(),
                        'ancestor_folder_id' => $binaryIds[$ancestor],
                        'descendant_folder_id' => $binaryIds[$descendant],
                        'depth' => $depth,
                    ], [
                        'workspace_id' => ParameterType::BINARY,
                        'ancestor_folder_id' => ParameterType::BINARY,
                        'descendant_folder_id' => ParameterType::BINARY,
                        'depth' => ParameterType::INTEGER,
                    ]);
                    $count++;
                    $ancestor = $parents[$ancestor] ?? null;
                    $depth++;
                }
            }

            return $count;
        });
    }
}
