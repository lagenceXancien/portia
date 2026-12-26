<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use AgentWork\Application\MissionFiles;
use Ai\Domain\Entities\DocumentEntity;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Easy\Router\Priority;
use File\Infrastructure\FileService;
use Presentation\Response\JsonResponse;
use Presentation\Response\PrivateFileResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;

/**
 * The short-lived link an Agent gave an application to a document of Portia (verrou 7, 08/12). No session: the
 * signature is the only proof, it names one file, and it ends after an hour.
 */
#[Route(path: '/agent-files/[uuid:documentId]/[uuid:fileId]', method: RequestMethod::GET, priority: Priority::HIGH)]
final class AgentFileLinkRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private MissionFiles $links,
        private EntityManagerInterface $em,
        private FileService $files,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $documentId = (string) $request->getAttribute('documentId');
        $fileId = (string) $request->getAttribute('fileId');
        $missing = new JsonResponse(['code' => 'link_expired_or_unknown'], StatusCode::NOT_FOUND, ['Cache-Control' => 'no-store']);
        if (!$this->links->accepts($documentId, $fileId, $request->getQueryParams())) {
            return $missing;
        }
        $document = $this->em->find(DocumentEntity::class, new Id($documentId));
        foreach ($document instanceof DocumentEntity ? $document->getFiles() : [] as $file) {
            if ((string) $file->getId() === $fileId) {
                return new PrivateFileResponse(
                    Api\Library\DownloadLibraryFileRequestHandler::says($document, $file)
                        ? (string) $document->getContent()->value
                        : $this->files->getFileStream($file),
                    Api\Library\DownloadLibraryFileRequestHandler::filename($document, basename($file->getObjectKey()->value)),
                    false,
                );
            }
        }

        return $missing;
    }
}
