<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\RedirectResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The App opens on Projects (Yves, 23/11): the project is where the work starts.
 *
 * Every way in lands on /app (after sign-in, the logo, « back to the app »), so this
 * one redirect moves them all. The old dashboard had no entry in the navigation.
 */
#[Route(path: '/', method: RequestMethod::GET)]
class IndexRequestHandler extends AppView implements
    RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new RedirectResponse('/app/work-folders');
    }
}
