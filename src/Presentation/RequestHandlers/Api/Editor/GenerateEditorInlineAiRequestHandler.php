<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use Ai\Domain\Services\AiServiceFactoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\EventStream\Streamer;
use Presentation\Validation\Validator;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;

#[Route(path: '/[uuid:id]/inline-ai', method: RequestMethod::POST)]
class GenerateEditorInlineAiRequestHandler extends EditorApi implements RequestHandlerInterface
{
    use InlineAiGeneration;

    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private Dispatcher $dispatcher,
        private Validator $validator,
        private AiServiceFactoryInterface $factory,
        private Streamer $streamer,
        private EntityManagerInterface $em,
        private EventDispatcherInterface $events,
        private WorkspaceModelAccessService $modelAccess,

        #[Inject('option.billing.negative_balance_enabled')]
        private bool $negativeBalance = false,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'action' => 'required|string|max:80',
            'selection' => 'sometimes|nullable|string',
            'block_markdown' => 'sometimes|nullable|string',
            'document_context' => 'sometimes|nullable|string',
            'instruction' => 'sometimes|nullable|string',
            'model' => 'sometimes|nullable|string',
        ]);

        $document = $this->document(
            $request,
            $this->dispatcher,
            $this->accessControl,
            Permission::LIBRARY_ITEM_EDIT
        );
        $payload = (object) $request->getParsedBody();
        $model = $this->resolveModel(
            (string) ($payload->model ?? $document->getModel()->value ?? ''),
            $document->getWorkspace()
        );

        $generator = $this->generate($model, [
            'action' => (string) $payload->action,
            'selection' => (string) ($payload->selection ?? ''),
            'block' => (string) ($payload->block_markdown ?? ''),
            'document' => (string) ($payload->document_context ?? $document->getContent()->value ?? ''),
            'instruction' => (string) ($payload->instruction ?? ''),
            'title' => (string) ($document->getTitle()->value ?? ''),
            // The page's instructions, then its folder's (e13).
            'guidance' => (new \Ai\Application\Services\DocumentInstructions($this->em ?? null))->prompt($document),
        ], $document->getWorkspace());

        return $this->eventStream($generator);
    }
}
