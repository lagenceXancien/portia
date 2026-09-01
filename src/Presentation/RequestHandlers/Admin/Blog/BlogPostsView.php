<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Blog;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Publication\Domain\Repositories\PublicationPostRepositoryInterface;
use Publication\Domain\ValueObjects\PostStatus;
use Publication\Domain\ValueObjects\PostType;

#[Route(path: '/posts', method: RequestMethod::GET)]
class BlogPostsView extends BlogAdminView implements RequestHandlerInterface
{
    public function __construct(
        private PublicationPostRepositoryInterface $posts,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $repo = $this->posts;

        if (!empty($query['q'])) {
            $repo = $repo->search((string) $query['q']);
        }

        if (!empty($query['status']) && in_array($query['status'], array_column(PostStatus::cases(), 'value'), true)) {
            $repo = $repo->filterByStatus(PostStatus::from((string) $query['status']));
        }

        if (!empty($query['type']) && in_array($query['type'], array_column(PostType::cases(), 'value'), true)) {
            $repo = $repo->filterByType(PostType::from((string) $query['type']));
        }

        $posts = iterator_to_array($repo->latest(100));

        return new ViewResponse('/templates/admin/blog/posts.twig', [
            'posts' => $posts,
            'filters' => [
                'q' => $query['q'] ?? '',
                'status' => $query['status'] ?? '',
                'type' => $query['type'] ?? '',
            ],
            'notice' => $query['notice'] ?? null,
        ]);
    }
}
