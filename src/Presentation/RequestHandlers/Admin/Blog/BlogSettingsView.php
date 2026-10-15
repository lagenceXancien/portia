<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Blog;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Publication\Application\Services\PublicationSiteManager;

#[Route(path: '/settings', method: RequestMethod::GET)]
class BlogSettingsView extends BlogAdminView implements RequestHandlerInterface
{
    public function __construct(
        private PublicationSiteManager $sites,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new ViewResponse('/templates/admin/blog/settings.twig', [
            'publication_site' => $this->sites->getOrCreate(),
            'notice' => $request->getQueryParams()['notice'] ?? null,
        ]);
    }
}
