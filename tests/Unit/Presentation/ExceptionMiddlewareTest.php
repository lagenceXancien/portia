<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\UriFactory;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\HttpException;
use Presentation\Middlewares\ExceptionMiddleware;
use Easy\Http\Message\StatusCode;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

final class ExceptionMiddlewareTest extends TestCase
{
    public function testStableHttpErrorCodeIsSerializedForApiClients(): void
    {
        $logger = $this->createStub(LoggerInterface::class);
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new HttpException(
                    'Generation already active.',
                    StatusCode::CONFLICT,
                    errorCode: 'generation_in_progress'
                );
            }
        };

        $middleware = new ExceptionMiddleware(new UriFactory(), $logger, false);
        $response = $middleware->process(
            new ServerRequest(uri: '/api/ai/conversations/id/messages', method: 'POST'),
            $handler
        );
        $payload = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('generation_in_progress', $payload['code']);
        self::assertSame('Generation already active.', $payload['message']);
    }

    public function testUnexpectedExceptionIsLoggedWithoutChangingHtmlResponseContract(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('error')
            ->with(
                'Unhandled request exception',
                self::callback(static function (array $context): bool {
                    return $context['exception'] instanceof RuntimeException
                        && $context['type'] === RuntimeException::class
                        && $context['method'] === 'GET'
                        && $context['path'] === '/app/coach';
                })
            );

        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new RuntimeException('Expected test exception');
            }
        };

        $middleware = new ExceptionMiddleware(new UriFactory(), $logger, false);
        $response = $middleware->process(
            new ServerRequest(uri: '/app/coach', method: 'GET'),
            $handler
        );

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
    }
}
