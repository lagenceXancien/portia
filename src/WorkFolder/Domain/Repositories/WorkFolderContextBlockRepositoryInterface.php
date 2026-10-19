<?php

declare(strict_types=1);

namespace WorkFolder\Domain\Repositories;

use Iterator;
use Shared\Domain\Repositories\RepositoryInterface;
use WorkFolder\Domain\Entities\WorkFolderContextBlockEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

interface WorkFolderContextBlockRepositoryInterface extends RepositoryInterface
{
    public function add(WorkFolderContextBlockEntity $block): static;

    public function remove(WorkFolderContextBlockEntity $block): static;

    public function ofSourceKey(string $sourceKey): ?WorkFolderContextBlockEntity;

    public function filterByFolder(WorkFolderEntity $folder): static;

    public function filterByWorkspace(WorkspaceEntity $workspace): static;

    /**
     * Excludes context sources whose authorization cannot be proven by the
     * work-folder access model. SharePoint content is retrieved exclusively
     * through the managed RAG path where Microsoft access is revalidated.
     */
    public function excludeExternalManagedSources(): static;

    /**
     * @return array<string,string> source_key => content_hash
     */
    public function hashMapForFolder(WorkFolderEntity $folder): array;

    /**
     * @param array<int,string> $sourceKeys
     * @return array<int,WorkFolderContextBlockEntity>
     */
    public function obsoleteForFolder(WorkFolderEntity $folder, array $sourceKeys): array;

    /**
     * @return Iterator<WorkFolderContextBlockEntity>
     */
    public function recentFirst(): Iterator;
}
