<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Blog;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Publication\Application\Services\PublicationSiteManager;
use Publication\Domain\Entities\PublicationPostEntity;
use Publication\Domain\Repositories\PublicationPostRepositoryInterface;
use Publication\Domain\Repositories\PublicationSendRepositoryInterface;
use Publication\Domain\ValueObjects\PostType;
use Shared\Domain\ValueObjects\Id;

#[Route(path: '/posts/new', method: RequestMethod::GET)]
#[Route(path: '/posts/[uuid:id]', method: RequestMethod::GET)]
class BlogPostView extends BlogAdminView implements RequestHandlerInterface
{
    public function __construct(
        private PublicationSiteManager $sites,
        private PublicationPostRepositoryInterface $posts,
        private PublicationSendRepositoryInterface $sends,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $id = $request->getAttribute('id');
        $query = $request->getQueryParams();

        if (!$id) {
            $post = new PublicationPostEntity($this->sites->getOrCreate(), '', PostType::ARTICLE);

            return new ViewResponse('/templates/admin/blog/post.twig', [
                'post' => $post,
                'send_history' => [],
                'is_new' => true,
                'notice' => $query['notice'] ?? null,
            ]);
        }

        try {
            $post = $this->posts->ofId(new Id((string) $id));
        } catch (\RuntimeException) {
            return new RedirectResponse('/admin/blog/posts');
        }

        return new ViewResponse('/templates/admin/blog/post.twig', [
            'post' => $post,
            'send_history' => iterator_to_array($this->sends->filterByPost($post)->latest(20)),
            'is_new' => false,
            'notice' => $query['notice'] ?? null,
        ]);
    }
}
