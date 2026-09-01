<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Blog;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Publication\Domain\Repositories\PublicationSubscriberRepositoryInterface;

#[Route(path: '/subscribers/export', method: RequestMethod::GET)]
class ExportSubscribersAction extends BlogAdminAction implements RequestHandlerInterface
{
    public function __construct(
        private PublicationSubscriberRepositoryInterface $subscribers,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $rows = ["email,status,source,subscribed_at,confirmed_at,unsubscribed_at"];

        foreach ($this->subscribers->latest(5000) as $subscriber) {
            $rows[] = implode(',', [
                $this->csv((string) $subscriber->getEmail()),
                $this->csv($subscriber->getStatus()->value),
                $this->csv($subscriber->getSource() ?? ''),
                $this->csv($subscriber->getSubscribedAt()?->format('Y-m-d H:i:s') ?? ''),
                $this->csv($subscriber->getConfirmedAt()?->format('Y-m-d H:i:s') ?? ''),
                $this->csv($subscriber->getUnsubscribedAt()?->format('Y-m-d H:i:s') ?? ''),
            ]);
        }

        return new Response(
            implode("\n", $rows),
            StatusCode::OK,
            [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="blog-subscribers.csv"',
            ]
        );
    }

    private function csv(string $value): string
    {
        return '"' . str_replace('"', '""', $value) . '"';
    }
}
