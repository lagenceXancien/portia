<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Blog;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Publication\Application\Services\PublicationSiteManager;
use Publication\Domain\Repositories\PublicationPostRepositoryInterface;
use Publication\Domain\ValueObjects\PostStatus;

#[Route(path: '/[:slug]', method: RequestMethod::GET)]
class BlogPostView extends BlogView implements RequestHandlerInterface
{
    public function __construct(
        private PublicationSiteManager $sites,
        private PublicationPostRepositoryInterface $posts,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $post = $this->posts->bySlug((string) $request->getAttribute('slug'));
        } catch (\RuntimeException) {
            return new RedirectResponse('/blog');
        }

        if ($post->getStatus() !== PostStatus::PUBLISHED) {
            return new RedirectResponse('/blog');
        }

        $post->incrementViewCount();
        $this->posts->add($post)->flush();

        return new ViewResponse('/templates/blog/post.twig', [
            'publication_site' => $this->sites->getOrCreate(),
            'post' => $post,
        ]);
    }
}
