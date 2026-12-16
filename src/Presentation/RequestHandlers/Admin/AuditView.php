<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Application\Services\AdminJournal;

/** The back-office log (custom admin roles, lot 5); the page reads it from the API. */
#[Route(path: '/audit', method: RequestMethod::GET)]
final class AuditView extends AbstractAdminViewRequestHandler implements RequestHandlerInterface
{
    /** @SuppressWarnings(PHPMD.UnusedFormalParameter) the request is imposed by the PSR-15 interface */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new ViewResponse('/templates/admin/audit.twig', ['events' => AdminJournal::EVENTS]);
    }
}
