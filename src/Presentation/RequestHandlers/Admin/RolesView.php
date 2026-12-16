<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** The list of the admin roles (custom admin roles, lot 3); the page loads them from the API. */
#[Route(path: '/roles', method: RequestMethod::GET)]
final class RolesView extends AbstractAdminViewRequestHandler implements RequestHandlerInterface
{
    /** @SuppressWarnings(PHPMD.UnusedFormalParameter) the request is imposed by the PSR-15 interface */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new ViewResponse('/templates/admin/roles.twig');
    }
}
