<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Application\Services\EditorDocumentMergeService;
use Ai\Application\Services\EditorDocumentRevisionService;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Title;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Middlewares\DemoEnvironmentMiddleware;
use Presentation\Resources\Api\EditorDocumentResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;

#[Middleware(DemoEnvironmentMiddleware::class)]
#[Route(path: '/[uuid:id]', method: RequestMethod::PATCH)]
class UpdateEditorDocumentRequestHandler extends EditorApi implements RequestHandlerInterface
{
    private EditorDocumentFormatter $formatter;

    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private Dispatcher $dispatcher,
        private Validator $validator,
        private EntityManagerInterface $em,
        private EditorDocumentMergeService $mergeService,
        private EditorDocumentRevisionService $revisionService,
        ?EditorDocumentFormatter $formatter = null
    ) {
        $this->formatter = $formatter ?? new EditorDocumentFormatter();
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'title' => 'sometimes|nullable|string|max:255',
            'content' => 'sometimes|nullable|string',
            'editor_value' => 'sometimes|array',
            'base_editor_value' => 'sometimes|array',
            'editor_version' => 'sometimes|integer',
            'tab_id' => 'sometimes|nullable|string|max:80',
        ]);

        $document = $this->document(
            $request,
            $this->dispatcher,
            $this->accessControl,
            Permission::LIBRARY_ITEM_EDIT
        );
        $payload = (object) $request->getParsedBody();

        $hasEditorValue = property_exists($payload, 'editor_value');
        $hasContent = property_exists($payload, 'content');
        $hasBaseEditorValue = property_exists($payload, 'base_editor_value')
            && is_array($payload->base_editor_value);

        if (
            property_exists($payload, 'editor_version')
            && (int) $payload->editor_version < $document->getEditorVersion()
        ) {
            if ($hasEditorValue && $hasBaseEditorValue) {
                $merge = $this->mergeService->merge(
                    $payload->base_editor_value,
                    $payload->editor_value,
                    $this->formatter->ensureEditorValue(
                        $document->getEditorValue(),
                        $document->getContent()->value ?? ''
                    )
                );

                if (($merge['status'] ?? null) === 'merged') {
                    if (property_exists($payload, 'title')) {
                        $document->setTitle(new Title($payload->title ?: null));
                        $this->syncTaskTitle($document, $payload);
                    }

                    $editorValue = $this->formatter->normalizeEditorValue($merge['merged']);
                    $document->setContent(new Content(
                        $this->formatter->editorValueToMarkdown($editorValue)
                    ));
                    $document->setEditorValue($editorValue);

                    /** @var UserEntity $user */
                    $user = $request->getAttribute(UserEntity::class);
                    $this->revisionService->record($document, $user, 'merge');
                    $this->em->flush();

                    return new JsonResponse(new EditorDocumentResource(
                        $document,
                        $this->formatter,
                        [
                            'collaboration' => [
                                'status' => 'merged',
                                'message' => __('Remote changes were merged with your edits.'),
                            ],
                        ]
                    ));
                }

                return new JsonResponse([
                    'message' => __('This document has conflicting block edits. Choose how to resolve them.'),
                    'document' => new EditorDocumentResource($document, $this->formatter),
                    'conflicts' => $merge['conflicts'] ?? [],
                ], StatusCode::CONFLICT);
            }

            return new JsonResponse([
                'message' => __('This document changed in another tab. Review the latest version before saving again.'),
                'document' => new EditorDocumentResource($document, $this->formatter),
            ], StatusCode::CONFLICT);
        }

        if (property_exists($payload, 'title')) {
            $document->setTitle(new Title($payload->title ?: null));
            $this->syncTaskTitle($document, $payload);
        }

        if ($hasEditorValue) {
            $editorValue = $this->formatter->normalizeEditorValue($payload->editor_value);
            $content = $hasContent
                ? (string) ($payload->content ?? '')
                : $this->formatter->editorValueToMarkdown($editorValue);

            if (($editorValue['blocks'] ?? []) === [] && trim($content) !== '') {
                $editorValue = $this->formatter->markdownToEditorValue($content);
            }

            $document->setContent(new Content($content));
            $document->setEditorValue(
                $editorValue,
                property_exists($payload, 'editor_version')
                    ? (int) $payload->editor_version
                    : null
            );
        } elseif ($hasContent) {
            $content = (string) ($payload->content ?? '');
            $document->setContent(new Content($content));

            if ($document->getEditorValue() === null) {
                $document->setEditorValue($this->formatter->markdownToEditorValue($content));
            }
        }

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $this->revisionService->record($document, $user);
        $this->em->flush();

        return new JsonResponse(
            new EditorDocumentResource($document, $this->formatter)
        );
    }

    private function syncTaskTitle(object $document, object $payload): void
    {
        if (!property_exists($payload, 'title')) {
            return;
        }

        $title = trim((string) ($payload->title ?? ''));
        if ($title === '') {
            return;
        }

        $taskId = $document->getMeta('work_folder_task_id');
        if (!is_string($taskId) || trim($taskId) === '') {
            return;
        }

        try {
            $task = $this->em->find(WorkFolderTaskEntity::class, new Id(trim($taskId)));
        } catch (Throwable) {
            return;
        }

        if (!$task instanceof WorkFolderTaskEntity) {
            return;
        }

        if (!$task->getFolder()->getWorkspace()->getId()->equals($document->getWorkspace()->getId())) {
            return;
        }

        $task->setTitle($title);
    }
}
