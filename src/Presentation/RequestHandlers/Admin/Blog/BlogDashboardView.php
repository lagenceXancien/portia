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
use Publication\Application\Services\PublicationStatsService;
use Publication\Domain\Repositories\PublicationPostRepositoryInterface;
use Publication\Domain\Repositories\PublicationSendRepositoryInterface;

#[Route(path: '', method: RequestMethod::GET)]
class BlogDashboardView extends BlogAdminView implements RequestHandlerInterface
{
    public function __construct(
        private PublicationSiteManager $sites,
        private PublicationStatsService $stats,
        private PublicationPostRepositoryInterface $posts,
        private PublicationSendRepositoryInterface $sends,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new ViewResponse('/templates/admin/blog/dashboard.twig', [
            'publication_site' => $this->sites->getOrCreate(),
            'stats' => $this->stats->getDashboardStats(),
            'recent_posts' => iterator_to_array($this->posts->latest(5)),
            'recent_sends' => iterator_to_array($this->sends->latest(5)),
            'notice' => $request->getQueryParams()['notice'] ?? null,
        ]);
    }
}
