<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Blog;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Publication\Domain\Repositories\PublicationSubscriberRepositoryInterface;
use Publication\Domain\ValueObjects\SubscriberStatus;
use Shared\Domain\ValueObjects\Id;

#[Route(path: '/subscribers/[uuid:id]/status', method: RequestMethod::POST)]
class UpdateSubscriberStatusAction extends BlogAdminAction implements RequestHandlerInterface
{
    public function __construct(
        private PublicationSubscriberRepositoryInterface $subscribers,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $subscriber = $this->subscribers->ofId(new Id((string) $request->getAttribute('id')));
        $payload = (array) ($request->getParsedBody() ?? []);
        $status = (string) ($payload['status'] ?? '');

        if ($status === SubscriberStatus::ACTIVE->value) {
            $subscriber->reactivate();
        } elseif ($status === SubscriberStatus::UNSUBSCRIBED->value) {
            $subscriber->unsubscribe(new \DateTime());
        } elseif (in_array($status, [SubscriberStatus::BOUNCED->value, SubscriberStatus::SUPPRESSED->value], true)) {
            $subscriber->setStatus(SubscriberStatus::from($status));
        }

        $this->subscribers->add($subscriber)->flush();

        return new RedirectResponse('/admin/blog/subscribers?notice=status-updated');
    }
}
