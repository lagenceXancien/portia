<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The Image or Video studio of the Chat's Studio mode, alone (Chat V2, 23/11).
 *
 * Every Chat page rendered both inline, with their models, options and styles
 * windows, for a mode most visits never use. The composer now fetches the one
 * chosen, the first time. Its models still come from /studio-models/{kind},
 * with the plan's grants, as before.
 */
#[Route(path: '/chat-studio-island', method: RequestMethod::GET)]
class ChatStudioIslandView extends AppView implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $params = $request->getQueryParams();
        $kind = (string) ($params['kind'] ?? '');
        $slot = (string) ($params['slot'] ?? 'chat');

        if (!in_array($kind, ['image', 'video'], true) || !preg_match('/^[a-z0-9-]{1,40}$/', $slot)) {
            throw new NotFoundException();
        }

        return new ViewResponse('/snippets/chat/studio-island.twig', [
            'kind' => $kind,
            'composer_testid' => $slot,
        ]);
    }
}
