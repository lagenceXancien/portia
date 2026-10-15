<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use ClientPresentation\Application\Services\ClientPresentationPublicAccess;
use ClientPresentation\Application\Services\ClientPresentationUnlockToken;
use ClientPresentation\Domain\Exceptions\ClientPresentationNotFoundException;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Easy\Router\Priority;
use File\Domain\Exceptions\FileNotFoundException;
use File\Domain\Repositories\FileRepositoryInterface;
use File\Infrastructure\FileService;
use Laminas\Diactoros\Stream;
use Presentation\AccessControls\StoredFileAccessControl;
use Presentation\Response\JsonResponse;
use Presentation\Response\RedirectResponse;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\FileSystem\CdnInterface;

#[Route(path: '/p/[:token]/assets/[:block_id]/[preview|thumbnail|download:kind]', method: RequestMethod::GET, priority: Priority::HIGH)]
class ClientPresentationPublicAssetRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private ClientPresentationRepositoryInterface $presentations,
        private ClientPresentationPublicAccess $publicAccess,
        private FileRepositoryInterface $files,
        private FileService $fileService,
        private CdnInterface $cdn,
        private StoredFileAccessControl $access,
        private ?ClientPresentationUnlockToken $unlockTokens = null,
    ) {
        $this->unlockTokens ??= new ClientPresentationUnlockToken();
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $presentation = $this->presentations->ofPublicToken((string) $request->getAttribute('token'));
        } catch (ClientPresentationNotFoundException) {
            return $this->notFound();
        }

        if (!$presentation->isPubliclyReadable()) {
            return new JsonResponse(['error' => 'Presentation link is not active.'], StatusCode::FORBIDDEN, ['Cache-Control' => 'no-store']);
        }

        // A protected presentation serves its files only with the proof
        // that the password was given (C2-33).
        $unlockToken = $request->getQueryParams()['u'] ?? null;
        if (!$this->unlockTokens->accepts($presentation, is_string($unlockToken) ? $unlockToken : null)) {
            return new JsonResponse(
                ['error' => 'Presentation is locked.'],
                StatusCode::FORBIDDEN,
                ['Cache-Control' => 'no-store']
            );
        }

        $blockId = (string) $request->getAttribute('block_id');
        $kind = (string) $request->getAttribute('kind');
        $signature = trim((string) ($request->getQueryParams()['s'] ?? ''));
        $block = $this->publicAccess->assetBlock($presentation, $blockId);
        if (!$block) {
            return $this->notFound();
        }

        $data = is_array($block['data'] ?? null) ? $block['data'] : [];
        $fileId = $this->publicAccess->fileIdForKind($data, $kind);
        if (!$fileId || !$this->publicAccess->signatureMatches($presentation, $blockId, $kind, $fileId, $signature)) {
            return new JsonResponse(['error' => 'Invalid presentation asset signature.'], StatusCode::FORBIDDEN, ['Cache-Control' => 'no-store']);
        }

        try {
            $file = $this->files->ofId(new Id($fileId));
        } catch (FileNotFoundException) {
            return $this->notFound();
        }

        // The content is saved as the editor sent it: a file id placed in
        // a block must be a file of the workspace that published (C2-32).
        $workspace = $presentation->getWorkspace()->getId();
        if (!$this->access->isOwnedByWorkspace($workspace, $file->getObjectKey()->value)) {
            return $this->notFound();
        }

        if ($file->getStorage()->value === $this->cdn->getAdapterLookupKey()) {
            $url = (string) $this->cdn->getTemporaryUrl($file->getObjectKey()->value);
            if ($this->publicAccess->isPublicRemoteUrl($url)) {
                // Shorter than the validity of a signed URL (US-072).
                return new RedirectResponse($url, StatusCode::FOUND, ['Cache-Control' => 'private, max-age=20']);
            }
        }

        $contents = $this->fileService->getFileContents($file);
        $stream = new Stream('php://temp', 'wb+');
        $stream->write($contents);
        $stream->rewind();

        return new Response(
            $stream,
            StatusCode::OK,
            [
                'Cache-Control' => 'private, max-age=300',
                'Content-Disposition' => ($kind === 'download' ? 'attachment' : 'inline')
                    . '; filename="' . basename($file->getObjectKey()->value) . '"',
                'Content-Length' => (string) strlen($contents),
                'Content-Type' => $this->mimeType($file->getExtension()),
            ]
        );
    }

    private function notFound(): JsonResponse
    {
        return new JsonResponse(['error' => 'Presentation asset not found.'], StatusCode::NOT_FOUND, ['Cache-Control' => 'no-store']);
    }

    private function mimeType(string $extension): string
    {
        return match (strtolower($extension)) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            'mp4' => 'video/mp4',
            'webm' => 'video/webm',
            'mov' => 'video/quicktime',
            'pdf' => 'application/pdf',
            default => 'application/octet-stream',
        };
    }
}
