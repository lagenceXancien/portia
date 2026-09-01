<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Blog;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Publication\Application\Services\PublicationSubscriberManager;

#[Route(path: '/unsubscribe/[*:token]', method: RequestMethod::GET)]
class BlogUnsubscribeRequestHandler extends BlogView implements RequestHandlerInterface
{
    public function __construct(
        private PublicationSubscriberManager $subscribers,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $subscriber = $this->subscribers->unsubscribe((string) $request->getAttribute('token'));

        return new RedirectResponse('/blog/subscribe?notice=' . ($subscriber ? 'unsubscribed' : 'invalid-token'));
    }
}
