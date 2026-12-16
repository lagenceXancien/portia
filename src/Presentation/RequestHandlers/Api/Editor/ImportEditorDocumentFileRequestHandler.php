<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Response\JsonResponse;
use Presentation\Services\EditorFileImport;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;

/**
 * The text of a file the person brings into a blank document. Nothing is
 * stored: the page puts the text in the editor, and saves it as its own.
 */
#[Route(path: '/[uuid:id]/import', method: RequestMethod::POST)]
class ImportEditorDocumentFileRequestHandler extends EditorApi implements RequestHandlerInterface
{
    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private Dispatcher $dispatcher,
        private EditorFileImport $import,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->document($request, $this->dispatcher, $this->accessControl, Permission::LIBRARY_ITEM_EDIT);

        return new JsonResponse($this->import->read($request->getUploadedFiles()['file'] ?? null));
    }
}
