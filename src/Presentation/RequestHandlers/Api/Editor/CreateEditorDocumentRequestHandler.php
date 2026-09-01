<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\Resources\Api\EditorDocumentResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/', method: RequestMethod::POST)]
class CreateEditorDocumentRequestHandler extends EditorApi implements RequestHandlerInterface
{
    private EditorDocumentFormatter $formatter;

    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private Dispatcher $dispatcher,
        private Validator $validator,
        private LibraryItemRepositoryInterface $documents,
        private EntityManagerInterface $em,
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
            'model' => 'sometimes|nullable|string',
        ]);

        $payload = (object) $request->getParsedBody();

        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        $content = (string) ($payload->content ?? '');
        $editorValue = property_exists($payload, 'editor_value')
            ? $this->formatter->normalizeEditorValue($payload->editor_value)
            : $this->formatter->markdownToEditorValue($content);

        if (($editorValue['blocks'] ?? []) === [] && trim($content) !== '') {
            $editorValue = $this->formatter->markdownToEditorValue($content);
        }

        if ($content === '' && ($editorValue['blocks'] ?? []) !== []) {
            $content = $this->formatter->editorValueToMarkdown($editorValue);
        }

        $document = new DocumentEntity(
            $workspace,
            $user,
            new Model($payload->model ?? null),
            new Title($payload->title ?? null)
        );
        $document->setContent(new Content($content));
        $document->setEditorValue($editorValue);

        $this->documents->add($document);
        $this->em->flush();

        return new JsonResponse(
            new EditorDocumentResource($document, $this->formatter),
            StatusCode::CREATED
        );
    }
}
