<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Blog;

 use Easy\Http\Message\RequestMethod;
 use Easy\Http\Message\StatusCode;
 use Easy\Router\Priority;
 use Easy\Router\Attributes\Route;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Publication\Application\Services\PublicationSiteManager;
use Publication\Application\Services\PublicationUrlGenerator;
use Publication\Domain\Repositories\PublicationPostRepositoryInterface;

#[Route(path: '/rss.xml', method: RequestMethod::GET, priority: Priority::HIGH)]
class BlogRssRequestHandler extends BlogView implements RequestHandlerInterface
{
    public function __construct(
        private PublicationSiteManager $sites,
        private PublicationPostRepositoryInterface $posts,
        private PublicationUrlGenerator $urls,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $site = $this->sites->getOrCreate();
        $items = iterator_to_array($this->posts->latestPublished(50));

        $xml = new \SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel></channel></rss>');
        $channel = $xml->channel;
        $channel->addChild('title', htmlspecialchars($site->getTitle()));
        $channel->addChild('link', $this->urls->blogUrl());
        $channel->addChild('description', htmlspecialchars($site->getDescription() ?: $site->getTitle()));

        foreach ($items as $post) {
            $item = $channel->addChild('item');
            $item->addChild('title', htmlspecialchars($post->getTitle()));
            $item->addChild('link', $this->urls->postUrl($post));
            $item->addChild('guid', $this->urls->postUrl($post));
            $item->addChild('description', htmlspecialchars($post->getExcerpt() ?: ''));
            if ($post->getPublishedAt()) {
                $item->addChild('pubDate', $post->getPublishedAt()->format(DATE_RSS));
            }
        }

        $response = new Response(
            'php://memory',
            StatusCode::OK,
            ['Content-Type' => 'application/rss+xml; charset=utf-8']
        );

        $response->getBody()->write($xml->asXML() ?: '');

        return $response;
    }
}
