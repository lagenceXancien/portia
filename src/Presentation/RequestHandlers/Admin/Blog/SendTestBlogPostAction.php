<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Blog;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Publication\Application\Services\PublicationMailer;
use Publication\Domain\Repositories\PublicationPostRepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

#[Route(path: '/posts/[uuid:id]/send-test', method: RequestMethod::POST)]
class SendTestBlogPostAction extends BlogAdminAction implements RequestHandlerInterface
{
    public function __construct(
        private PublicationPostRepositoryInterface $posts,
        private PublicationMailer $mailer,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $post = $this->posts->ofId(new Id((string) $request->getAttribute('id')));

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $this->mailer->sendPreview(
            $post->getSite(),
            $post,
            $user->requireContactEmail()->value,
        );

        return new RedirectResponse('/admin/blog/posts/' . $post->getId() . '?notice=test-sent');
    }
}
