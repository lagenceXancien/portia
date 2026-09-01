<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Blog;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Publication\Application\Services\PublicationSiteManager;
use Publication\Domain\Repositories\PublicationPostRepositoryInterface;

#[Route(path: '', method: RequestMethod::GET)]
class BlogIndexView extends BlogView implements RequestHandlerInterface
{
    public function __construct(
        private PublicationSiteManager $sites,
        private PublicationPostRepositoryInterface $posts,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new ViewResponse('/templates/blog/index.twig', [
            'publication_site' => $this->sites->getOrCreate(),
            'posts' => iterator_to_array($this->posts->latestPublished(24)),
            'notice' => $request->getQueryParams()['notice'] ?? null,
        ]);
    }
}
