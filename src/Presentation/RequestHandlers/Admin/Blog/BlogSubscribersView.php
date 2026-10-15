<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Blog;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Publication\Domain\Repositories\PublicationSubscriberRepositoryInterface;
use Publication\Domain\ValueObjects\SubscriberStatus;

#[Route(path: '/subscribers', method: RequestMethod::GET)]
class BlogSubscribersView extends BlogAdminView implements RequestHandlerInterface
{
    public function __construct(
        private PublicationSubscriberRepositoryInterface $subscribers,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $repo = $this->subscribers;

        if (!empty($query['q'])) {
            $repo = $repo->search((string) $query['q']);
        }

        if (!empty($query['status']) && in_array($query['status'], array_column(SubscriberStatus::cases(), 'value'), true)) {
            $repo = $repo->filterByStatus(SubscriberStatus::from((string) $query['status']));
        }

        return new ViewResponse('/templates/admin/blog/subscribers.twig', [
            'subscribers' => iterator_to_array($repo->latest(200)),
            'filters' => [
                'q' => $query['q'] ?? '',
                'status' => $query['status'] ?? '',
            ],
            'notice' => $query['notice'] ?? null,
        ]);
    }
}
