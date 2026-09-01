<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Blog;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Publication\Application\Services\PublicationPostPublisher;
use Publication\Domain\Repositories\PublicationPostRepositoryInterface;
use Shared\Domain\ValueObjects\Id;

#[Route(path: '/posts/[uuid:id]/schedule', method: RequestMethod::POST)]
class ScheduleBlogPostAction extends BlogAdminAction implements RequestHandlerInterface
{
    public function __construct(
        private PublicationPostRepositoryInterface $posts,
        private PublicationPostPublisher $publisher,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $payload = (array) ($request->getParsedBody() ?? []);
        $date = trim((string) ($payload['scheduled_at'] ?? ''));
        $post = $this->posts->ofId(new Id((string) $request->getAttribute('id')));

        if ($date === '') {
            return new RedirectResponse('/admin/blog/posts/' . $post->getId() . '?notice=missing-schedule');
        }

        $scheduledAt = new \DateTimeImmutable($date);
        $this->publisher->schedule($post, $scheduledAt);

        return new RedirectResponse('/admin/blog/posts/' . $post->getId() . '?notice=scheduled');
    }
}
