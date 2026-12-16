<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Response\DownloadResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Documents\DocxGenerator;
use Shared\Infrastructure\Pdf\SimplePdfGenerator;

/** A page of the editor as a file to send (essai 15/12): Word or PDF, named after its title. */
#[Route(path: '/[uuid:id]/export/[docx|pdf:format]', method: RequestMethod::GET)]
class ExportEditorDocumentRequestHandler extends EditorApi implements RequestHandlerInterface
{
    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private Dispatcher $dispatcher,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $document = $this->document($request, $this->dispatcher, $this->accessControl, Permission::LIBRARY_ITEM_READ);
        $format = (string) $request->getAttribute('format');
        $title = self::baseName((string) $document->getTitle()->value);
        $content = (string) $document->getContent()->value;
        $body = $format === 'docx'
            ? (new DocxGenerator())->generate($title, trim($content) !== '' ? $content : $title . ' ')
            : (new SimplePdfGenerator())->generate($title, $content);

        return new DownloadResponse($body, ($title !== '' ? $title : 'document') . '.' . $format);
    }

    /** The title without a file extension an Agent gave it (« devis.md » → « devis »). */
    public static function baseName(string $title): string
    {
        return trim((string) preg_replace('/\.(md|markdown|txt|docx?|pdf|html?)$/i', '', trim($title)));
    }
}
