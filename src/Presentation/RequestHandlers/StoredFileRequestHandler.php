<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Easy\Router\Priority;
use Presentation\Response\JsonResponse;
use Presentation\Response\RedirectResponse;
use Presentation\Services\StoredFileDelivery;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/**
 * Serves the files kept in the object storage (US-072).
 *
 * The web server sends here every /uploads/ request it cannot answer from the
 * local disk. The bucket is private: the application checks that the caller
 * may read the file, then redirects to a storage URL signed for a short time.
 */
#[Route(path: '/uploads/[**:path]', method: RequestMethod::GET, priority: Priority::HIGH)]
class StoredFileRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    /** The browser may reuse the redirection slightly less long than it is valid. */
    private const CACHE_MARGIN = 30;

    public function __construct(
        private StoredFileDelivery $delivery,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $request->getAttribute(UserEntity::class);
        $url = $this->delivery->storageUrl(
            (string) $request->getAttribute('path'),
            $request->getQueryParams(),
            $user instanceof UserEntity ? $user : null,
        );

        if ($url === null) {
            return new JsonResponse(
                ['error' => 'File not found.'],
                StatusCode::NOT_FOUND,
                ['Cache-Control' => 'no-store'],
            );
        }

        return new RedirectResponse($url, StatusCode::FOUND, [
            'Cache-Control' => 'private, max-age=' . max(0, $this->delivery->validity() - self::CACHE_MARGIN),
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
