<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Blog;

 use Easy\Http\Message\RequestMethod;
 use Easy\Router\Priority;
 use Easy\Router\Attributes\Route;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Publication\Application\Services\PublicationSiteManager;
use Publication\Application\Services\PublicationSubscriberManager;

#[Route(path: '/subscribe', method: RequestMethod::GET, priority: Priority::HIGH)]
#[Route(path: '/subscribe', method: RequestMethod::POST, priority: Priority::HIGH)]
class BlogSubscribeView extends BlogView implements RequestHandlerInterface
{
    public function __construct(
        private PublicationSiteManager $sites,
        private PublicationSubscriberManager $subscribers,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if ($request->getMethod() === RequestMethod::POST->value) {
            $payload = (array) ($request->getParsedBody() ?? []);
            $email = trim((string) ($payload['email'] ?? ''));

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return new RedirectResponse('/blog/subscribe?notice=invalid-email');
            }

            $subscriber = $this->subscribers->subscribe($email, 'blog_subscribe_page');

            if ($subscriber->getStatus()->value === 'active') {
                return new RedirectResponse('/blog/subscribe?notice=already-subscribed');
            }

            return new RedirectResponse('/blog/subscribe?notice=pending');
        }

        return new ViewResponse('/templates/blog/subscribe.twig', [
            'publication_site' => $this->sites->getOrCreate(),
            'notice' => $request->getQueryParams()['notice'] ?? null,
        ]);
    }
}
