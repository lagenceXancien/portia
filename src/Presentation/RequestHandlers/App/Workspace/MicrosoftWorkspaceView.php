<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App\Workspace;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The Microsoft 365 setup moved into AX Brain › Settings (lot 1). The old
 * address stays for bookmarks and for the Microsoft callbacks, which come
 * back here with their outcome in the query string.
 */
#[Route(path: '/microsoft', method: RequestMethod::GET)]
final class MicrosoftWorkspaceView extends WorkspaceView implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getUri()->getQuery();

        return new RedirectResponse('/app/workspace/ax-brain' . ($query === '' ? '' : '?' . $query));
    }
}
