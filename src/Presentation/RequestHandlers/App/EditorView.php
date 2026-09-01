<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\EditorDocumentResource;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Services\ModelRegistry;
use Throwable;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/editor/[uuid:id]?', method: RequestMethod::GET)]
class EditorView extends AppView implements RequestHandlerInterface
{
    private const CHAT_MODEL_CATEGORIES = [
        'instant' => [
            'label' => 'Instant',
            'description' => 'Rapide pour les questions simples.',
        ],
        'standard' => [
            'label' => 'Standard',
            'description' => 'Equilibre recommande pour le quotidien.',
        ],
        'pro' => [
            'label' => 'Pro',
            'description' => 'Meilleure qualite pour documents et analyses.',
        ],
        'expert' => [
            'label' => 'Expert',
            'description' => 'Raisonnement fort pour demandes complexes.',
        ],
    ];

    public function __construct(
        private Dispatcher $dispatcher,
        private LibraryItemAccessControl $accessControl,
        private ModelRegistry $registry,
        private EditorDocumentFormatter $formatter,
        private WorkFolderTaskRepositoryInterface $tasks,
        #[Inject('option.features.writer.is_enabled')]
        private bool $isEnabled = true,
        #[Inject('option.features.chat.model_categories')]
        private mixed $modelCategories = []
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->isEnabled) {
            return new RedirectResponse('/app');
        }

        $data = [
            'services' => $this->getServices($request),
        ];

        $id = $request->getAttribute('id');
        if (!$id) {
            return new ViewResponse('/templates/app/editor.twig', $data);
        }

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        try {
            $item = $this->dispatcher->dispatch(new ReadLibraryItemCommand($id));
        } catch (LibraryItemNotFoundException) {
            return new RedirectResponse('/app/editor');
        }

        if (
            !$item instanceof DocumentEntity
            || !$item->getWorkspace()->getId()->equals($workspace->getId())
            || !$this->accessControl->isGranted(Permission::LIBRARY_ITEM_READ, $user, $item)
        ) {
            return new RedirectResponse('/app/editor');
        }

        $workFolderMeta = $this->workFolderMeta($item);
        $taskTitleFallback = $this->taskTitleFallback($item, $workspace);

        if ($workFolderMeta !== null) {
            if ($taskTitleFallback !== null) {
                $workFolderMeta['task_title'] = $taskTitleFallback;
            }

            $data['active_menu'] = '/app/work-folders';
            $data['editor_work_folder_href'] = $workFolderMeta['href'];
        }

        $extra = [
            'work_folder' => $workFolderMeta,
        ];

        if ($taskTitleFallback !== null && trim((string) ($item->getTitle()->value ?? '')) === '') {
            $extra['title'] = $taskTitleFallback;
        }

        $data['document'] = new EditorDocumentResource($item, $this->formatter, $extra);
        $data['model'] = $item->getModel()->value;

        return new ViewResponse('/templates/app/editor.twig', $data);
    }

    /**
     * @return null|array<string,string>
     */
    private function workFolderMeta(DocumentEntity $document): ?array
    {
        $folderId = $document->getMeta('work_folder_id');
        if (!is_string($folderId) || trim($folderId) === '') {
            return null;
        }

        $meta = [
            'id' => $folderId,
            'href' => '/app/work-folders/' . $folderId,
        ];

        $folderName = $document->getMeta('work_folder_name');
        if (is_string($folderName) && trim($folderName) !== '') {
            $meta['name'] = trim($folderName);
        }

        $taskId = $document->getMeta('work_folder_task_id');
        if (is_string($taskId) && trim($taskId) !== '') {
            $meta['task_id'] = trim($taskId);
        }

        $sourceTaskId = $document->getMeta('work_folder_source_task_id');
        if (is_string($sourceTaskId) && trim($sourceTaskId) !== '') {
            $meta['source_task_id'] = trim($sourceTaskId);
        }

        $parentId = $document->getMeta('work_folder_parent_id');
        if (is_string($parentId) && trim($parentId) !== '') {
            $meta['parent_id'] = trim($parentId);
            $meta['parent_href'] = '/app/work-folders/' . trim($parentId);
        }

        $parentName = $document->getMeta('work_folder_parent_name');
        if (is_string($parentName) && trim($parentName) !== '') {
            $meta['parent_name'] = trim($parentName);
        }

        return $meta;
    }

    private function taskTitleFallback(DocumentEntity $document, WorkspaceEntity $workspace): ?string
    {
        $taskId = $document->getMeta('work_folder_task_id');
        if (!is_string($taskId) || trim($taskId) === '') {
            return null;
        }

        try {
            $task = $this->tasks->ofId(new Id(trim($taskId)));
        } catch (Throwable) {
            return null;
        }

        if (!$task->getFolder()->getWorkspace()->getId()->equals($workspace->getId())) {
            return null;
        }

        if (!$task->getDocument()->getId()->equals($document->getId())) {
            return null;
        }

        $title = trim($task->getTitle());

        return $title === '' ? null : $title;
    }

    private function getServices(ServerRequestInterface $request): array
    {
        $granted = [];
        $categories = $this->normalizeModelCategories($this->modelCategories);

        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $subscription = $workspace->getSubscription();

        if ($subscription) {
            $granted = $subscription->getPlan()->getConfig()->models;
        }

        $services = [];
        foreach ($this->registry['directory'] as $service) {
            $models = array_filter(
                $service['models'],
                fn($model) => $model['type'] === 'llm'
                    && ($model['enabled'] ?? false)
            );

            array_walk(
                $models,
                function (&$model) use ($granted, $categories) {
                    unset($model['rates']);
                    $model['granted'] = $granted === null
                        || ($granted[$model['key']] ?? false);
                    $category = $this->modelCategory((string) ($model['key'] ?? ''), $categories);
                    $model['chat_category'] = $category;
                    $model['chat_category_label'] = self::CHAT_MODEL_CATEGORIES[$category]['label'];
                    $model['chat_category_description'] = self::CHAT_MODEL_CATEGORIES[$category]['description'];
                }
            );

            $models = array_values($models);
            if ($models === []) {
                continue;
            }

            $service['models'] = $models;
            $accepted = ['key', 'name', 'icon', 'models'];
            $services[] = array_intersect_key($service, array_flip($accepted));
        }

        return $services;
    }

    /**
     * @return array<string,string>
     */
    private function normalizeModelCategories(mixed $value): array
    {
        if ($value instanceof \stdClass) {
            $value = (array) $value;
        }

        if (!is_array($value)) {
            return [];
        }

        $normalized = [];
        foreach ($value as $model => $category) {
            if (!is_scalar($model) || !is_scalar($category)) {
                continue;
            }

            $category = (string) $category;
            if (!array_key_exists($category, self::CHAT_MODEL_CATEGORIES)) {
                continue;
            }

            $normalized[(string) $model] = $category;
        }

        return $normalized;
    }

    /**
     * @param array<string,string> $categories
     */
    private function modelCategory(string $modelKey, array $categories): string
    {
        return $categories[$modelKey] ?? 'standard';
    }
}
