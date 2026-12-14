<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Easy\Http\Server\DispatcherInterface;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\ServerRequestHandler;
use Realtime\Application\RequestingPage;
use RuntimeException;
use Shared\Infrastructure\Performance\PerformanceRecorder;
use Tests\Support\Fixtures;

/**
 * The container keeps one RequestingPage for the life of the process (security review of 14/12, lot 5b): in a
 * persistent worker, a request must never inherit who sent the previous one, nor that its page listened.
 */
final class ServerRequestHandlerTest extends TestCase
{
    public function testARequestNeverInheritsThePreviousRequestsSenderNorItsListeningPage(): void
    {
        $page = new RequestingPage();
        $seen = [];
        $dispatcher = $this->createMock(DispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(function () use ($page, &$seen): never {
            // The earliest point a route, a middleware or a handler could read it.
            $seen[] = [$page->senderId(), $page->listens()];

            throw new RuntimeException('stop here');
        });
        $handler = new ServerRequestHandler($dispatcher, new PerformanceRecorder(false, 0.0), $page);

        // The previous request in this process: the Chat's page sent it, and said it listens.
        [$user] = Fixtures::userAndWorkspace();
        $page->sentBy($user);
        $page->saysItListens();

        try {
            $handler->handle(new ServerRequest([], [], '/api/ai/conversations', 'POST'));
            self::fail('the dispatcher stops the request');
        } catch (RuntimeException $e) {
            self::assertSame('stop here', $e->getMessage());
        }

        self::assertSame([[null, false]], $seen, 'a request with no sender sees no sender and no listening page');
        self::assertNull($page->senderId());
        self::assertFalse($page->listens());
    }
}
