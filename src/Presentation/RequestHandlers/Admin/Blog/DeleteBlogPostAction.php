<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Blog;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Publication\Domain\Repositories\PublicationPostRepositoryInterface;
use Shared\Domain\ValueObjects\Id;

#[Route(path: '/posts/[uuid:id]/delete', method: RequestMethod::POST)]
class DeleteBlogPostAction extends BlogAdminAction implements RequestHandlerInterface
{
    public function __construct(
        private PublicationPostRepositoryInterface $posts,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $post = $this->posts->ofId(new Id((string) $request->getAttribute('id')));
        $this->posts->remove($post)->flush();

        return new RedirectResponse('/admin/blog/posts?notice=deleted');
    }
}
