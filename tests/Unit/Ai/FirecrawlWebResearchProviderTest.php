<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\WebResearch\FirecrawlWebResearchProvider;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

final class FirecrawlWebResearchProviderTest extends TestCase
{
    public function testSearchSendsJsonToV2EndpointAndReadsCredits(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::once())
            ->method('sendRequest')
            ->with(self::callback(function (RequestInterface $request): bool {
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);

                return (string) $request->getUri() === 'https://api.firecrawl.dev/v2/search'
                    && $request->getHeaderLine('Authorization') === 'Bearer test-key'
                    && $body['query'] === 'test';
            }))
            ->willReturn($this->response('{"success":true,"data":{"web":[]},"creditsUsed":5,"id":"job-1"}'));

        $provider = new FirecrawlWebResearchProvider(
            $client,
            new RequestFactory(),
            new StreamFactory(),
            'firecrawl',
            'test-key'
        );

        $response = $provider->search(['query' => 'test']);

        self::assertSame(5, $response->creditsUsed);
        self::assertSame('job-1', $response->id);
    }

    private function response(string $body, int $status = 200): ResponseInterface
    {
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('getContents')->willReturn($body);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn($status);
        $response->method('getBody')->willReturn($stream);

        return $response;
    }
}
