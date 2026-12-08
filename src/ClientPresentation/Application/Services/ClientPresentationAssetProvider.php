<?php

declare(strict_types=1);

namespace ClientPresentation\Application\Services;

use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Dataset\Domain\Entities\FileUnitEntity;
use Dataset\Domain\Entities\LinkUnitEntity;
use Dataset\Domain\Exceptions\DataUnitNotFoundException;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use Ai\Infrastructure\Services\DocumentReader\DocumentReader;
use File\Infrastructure\FileService;
use Throwable;
use Presentation\Resources\Api\FileResource;
use Shared\Domain\ValueObjects\SortDirection;
use User\Domain\Entities\UserEntity;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;
use VisualStudio\Domain\Repositories\VisualStudioProjectRepositoryInterface;
use WorkFolder\Application\Services\WorkFolderLinkResolver;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderItemEntity;
use WorkFolder\Domain\Entities\WorkFolderLinkEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Repositories\WorkFolderItemRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderLinkRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;

final class ClientPresentationAssetProvider
{
    private ClientPresentationAssetFormatter $formatter;

    public function __construct(
        private WorkFolderItemRepositoryInterface $items,
        private WorkFolderLinkRepositoryInterface $links,
        private WorkFolderTaskRepositoryInterface $tasks,
        private LibraryItemRepositoryInterface $libraryItems,
        private WorkFolderLinkResolver $resolver,
        private ?DataUnitRepositoryInterface $dataUnits = null,
        private ?VisualStudioProjectRepositoryInterface $visualStudioProjects = null,
        private ?WorkFolderRepositoryInterface $folders = null,
        private ?FileService $files = null,
        private ?DocumentReader $reader = null,
        private ?\Presentation\AccessControls\LibraryItemAccessControl $access = null,
    ) {
        $this->formatter = new ClientPresentationAssetFormatter();
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function assetsForFolder(WorkFolderEntity $folder, ?UserEntity $viewer = null): array
    {
        $assets = [];

        $context = trim((string) $folder->getSummary());
        if ($context !== '') {
            $assets[] = $this->folderContextAsset($folder, $context);
        }

        foreach ($this->items->filterByFolder($folder) as $item) {
            if ($item instanceof WorkFolderItemEntity) {
                $assets[] = $this->folderItemAsset($item);
            }
        }

        foreach ($this->tasks->filterByFolder($folder) as $task) {
            if ($task instanceof WorkFolderTaskEntity) {
                $assets[] = $this->formatter->taskAsset($task, $viewer);
            }
        }

        foreach ($this->links->filterByFolder($folder) as $link) {
            if (!$link instanceof WorkFolderLinkEntity) {
                continue;
            }

            $asset = $this->linkAsset($link, $viewer);
            if ($asset !== null) {
                $assets[] = $asset;
            }
        }

        // A creation filed in the project without a link to it (22/11): the project page shows it, so does this.
        if ($viewer !== null && $this->access !== null) {
            $linked = array_filter(array_map(static fn (array $asset): string => (string) ($asset['metadata']['resource_id'] ?? ''), $assets));
            foreach ($this->filedItems($folder) as $item) {
                if (in_array((string) $item->getId(), $linked, true) || $item instanceof \Ai\Domain\Entities\ConversationEntity
                    || $item->isTrashed() || !$this->access->isGranted(\Presentation\AccessControls\Permission::LIBRARY_ITEM_READ, $viewer, $item)) {
                    continue;
                }
                $assets[] = $this->formatter->libraryItemAsset([
                    'id' => 'library:' . (string) $item->getId(),
                    'type' => 'asset',
                    'title' => (string) $item->getTitle()->value,
                    'description' => '',
                    'thumbnail_url' => null,
                    'preview_url' => null,
                    'source' => 'library_item',
                    'presentation_mode' => 'attachment',
                    'metadata' => ['library_item_id' => (string) $item->getId(), 'resource_id' => (string) $item->getId()],
                ], $item);
            }
        }

        if ($this->folders !== null) {
            foreach ($this->folders->filterByParent($folder)->sortByName(SortDirection::ASC) as $child) {
                if ($child instanceof WorkFolderEntity) {
                    $assets[] = $this->childFolderAsset($child);
                }
            }
        }

        if ($viewer !== null && $this->visualStudioProjects !== null) {
            $projects = $this->visualStudioProjects
                ->filterByWorkspace($folder->getWorkspace())
                ->filterByUser($viewer)
                ->filterByStatus(VisualStudioProjectEntity::STATUS_ACTIVE)
                ->sortByUpdated(SortDirection::DESC);

            foreach ($projects as $project) {
                if (!$project instanceof VisualStudioProjectEntity) {
                    continue;
                }

                $metadata = $project->getMetadata() ?? [];
                if (
                    ($metadata['document_type'] ?? null) !== 'visual_studio_template'
                    && (string) ($metadata['work_folder_id'] ?? '') === (string) $folder->getId()
                ) {
                    $assets[] = $this->visualStudioAsset($project);
                }
            }
        }

        return array_values($assets);
    }

    /**
     * The creations filed in the project and its subfolders (08/12): a process files the brief in « 1. Brief ».
     * ponytail: the last 100 of each of 30 folders at most; page them if projects grow.
     *
     * @return iterable<\Ai\Domain\Entities\AbstractLibraryItemEntity>
     */
    private function filedItems(WorkFolderEntity $folder): iterable
    {
        $queue = [$folder];
        for ($seen = 0; $queue !== [] && $seen < 30; $seen++) {
            $in = array_shift($queue);
            yield from $this->libraryItems
                ->filterByWorkspace($in->getWorkspace())
                ->filterByMetaValue('work_folder_id', (string) $in->getId())
                ->excludeMetaKey('work_folder_task_id')
                ->onlyCreations()
                ->setMaxResults(new \Shared\Domain\ValueObjects\MaxResults(100));
            foreach ($this->folders?->filterByParent($in)->filterNotTrashed() ?? [] as $child) {
                $queue[] = $child;
            }
        }
    }

    public function assetById(
        WorkFolderEntity $folder,
        string $id,
        ?UserEntity $viewer = null,
    ): ?array {
        foreach ($this->assetsForFolder($folder, $viewer) as $asset) {
            if (($asset['id'] ?? null) === $id) {
                return $asset;
            }
        }

        return null;
    }

    private function folderContextAsset(WorkFolderEntity $folder, string $context): array
    {
        return [
            'id' => 'folder:' . (string) $folder->getId() . ':context',
            'type' => 'folder_context',
            'title' => __('Project summary'),
            'description' => $context,
            'thumbnail_url' => null,
            'preview_url' => '/app/work-folders/' . (string) $folder->getId(),
            'source' => 'work_folder',
            'presentation_mode' => 'native_text',
            'metadata' => [
                'folder_id' => (string) $folder->getId(),
                'folder_type' => $folder->getType()->value,
                'text' => $context,
            ],
        ];
    }

    private function folderItemAsset(WorkFolderItemEntity $item): array
    {
        $text = trim((string) $item->getBody());

        return [
            'id' => 'item:' . (string) $item->getId(),
            'type' => $item->getType()->value,
            'title' => $item->getTitle(),
            'description' => $text,
            'thumbnail_url' => null,
            'preview_url' => null,
            'source' => 'work_folder_item',
            'presentation_mode' => 'native_text',
            'metadata' => [
                'item_id' => (string) $item->getId(),
                'text' => $text,
            ],
        ];
    }

    private function linkAsset(WorkFolderLinkEntity $link, ?UserEntity $viewer): ?array
    {
        $resolved = $this->resolver->resolve($link, $viewer);
        if (!$resolved['is_available']) {
            return null;
        }

        if (
            in_array(
                $link->getType(),
                [
                    WorkFolderLinkType::LIBRARY_ITEM,
                    WorkFolderLinkType::CONVERSATION,
                ],
                true
            )
        ) {
            try {
                $item = $this->libraryItems->ofId($link->getResourceId());
            } catch (LibraryItemNotFoundException) {
                return null;
            }

            $asset = $this->formatter->libraryItemAsset($this->baseLinkAsset($link, $resolved), $item);

            // A deliverable or an imported file keeps its text in the file.
            if (
                $item instanceof DocumentEntity
                && ($asset['metadata']['text'] ?? '') === ''
                && ($text = $this->attachmentText($item)) !== ''
            ) {
                $asset['metadata']['text'] = $text;
                $asset['metadata']['excerpt'] = mb_substr(strip_tags($text), 0, 320);
            }

            return $asset;
        }

        if (
            in_array($link->getType(), [WorkFolderLinkType::SOURCE, WorkFolderLinkType::FILE], true)
            && $this->dataUnits !== null
        ) {
            try {
                $unit = $this->dataUnits->ofId($link->getResourceId());
            } catch (DataUnitNotFoundException) {
                return null;
            }

            $asset = $this->baseLinkAsset($link, $resolved);
            if ($unit instanceof FileUnitEntity) {
                $file = $unit->getFile();
                $resource = (new FileResource(
                    $file,
                    '/api/sources/' . (string) $unit->getId() . '/content',
                ))->jsonSerialize();
                $asset['type'] = 'file';
                $asset['file_id'] = (string) $file->getId();
                $asset['preview_url'] = $resource['url'] ?? $asset['preview_url'];
                $asset['metadata']['file_id'] = (string) $file->getId();
                $asset['metadata']['extension'] = $resource['extension'] ?? null;
                $asset['metadata']['size'] = $resource['size'] ?? null;
            } elseif ($unit instanceof LinkUnitEntity) {
                $asset['type'] = 'link';
                $asset['preview_url'] = $unit->getUrl()->value;
                $asset['metadata']['url'] = $unit->getUrl()->value;
            }

            return $asset;
        }

        return $this->baseLinkAsset($link, $resolved);
    }

    /**
     * The text of a document's attached file, or '' when it has none that reads.
     *
     * ponytail: read at every listing; fetch per asset if folders grow large.
     */
    private function attachmentText(DocumentEntity $document): string
    {
        $file = $document->getAttachment();
        if ($file === null || $this->files === null || $this->reader === null || $file->getSize()->value > 5 * 1024 * 1024) {
            return '';
        }

        try {
            $stream = $this->files->getFileStream($file);
            try {
                $bytes = (string) stream_get_contents($stream, 5 * 1024 * 1024);
            } finally {
                fclose($stream);
            }

            $extension = strtolower(pathinfo($file->getObjectKey()->value, PATHINFO_EXTENSION));
            $text = in_array($extension, ['txt', 'md', 'markdown'], true)
                ? $bytes
                : (string) $this->reader->read($bytes, $extension);
        } catch (Throwable) {
            return '';
        }

        return mb_check_encoding($text, 'UTF-8') ? trim($text) : '';
    }

    private function baseLinkAsset(WorkFolderLinkEntity $link, array $resolved): array
    {
        return [
            'id' => 'link:' . (string) $link->getId(),
            'type' => (string) ($resolved['object'] ?? $link->getType()->value),
            'title' => $link->getTitle() ?: (string) ($resolved['title'] ?? $link->getType()->value),
            'description' => (string) ($resolved['description'] ?? ''),
            'thumbnail_url' => null,
            'preview_url' => $resolved['href'] ?? null,
            'source' => 'work_folder_link',
            'presentation_mode' => 'attachment',
            'metadata' => [
                'link_id' => (string) $link->getId(),
                'task_id' => $link->getTask() ? (string) $link->getTask()->getId() : null,
                'resource_id' => (string) $link->getResourceId(),
                'resolved_object' => $resolved['object'] ?? null,
            ],
        ];
    }

    private function childFolderAsset(WorkFolderEntity $folder): array
    {
        return [
            'id' => 'folder:' . (string) $folder->getId(),
            'type' => 'work_folder',
            'title' => $folder->getName(),
            'description' => trim((string) $folder->getSummary()),
            'thumbnail_url' => null,
            'preview_url' => '/app/work-folders/' . (string) $folder->getId(),
            'source' => 'child_work_folder',
            'presentation_mode' => 'attachment',
            'metadata' => [
                'folder_id' => (string) $folder->getId(),
                'folder_type' => $folder->getType()->value,
                'status' => $folder->getStatus()->value,
            ],
        ];
    }

    private function visualStudioAsset(VisualStudioProjectEntity $project): array
    {
        $flow = $project->getFlow();
        $nodes = is_array($flow['nodes'] ?? null) ? count($flow['nodes']) : 0;
        $edges = is_array($flow['edges'] ?? null) ? count($flow['edges']) : 0;

        return [
            'id' => 'visual-studio:' . (string) $project->getId(),
            'type' => 'visual_studio',
            'title' => $project->getTitle(),
            'description' => sprintf(__('%d nodes · %d links'), $nodes, $edges),
            'thumbnail_url' => null,
            'preview_url' => '/app/visual-studio?project=' . rawurlencode((string) $project->getId()),
            'source' => 'visual_studio_project',
            'presentation_mode' => 'attachment',
            'metadata' => [
                'project_id' => (string) $project->getId(),
                'nodes_count' => $nodes,
                'edges_count' => $edges,
            ],
        ];
    }
}
