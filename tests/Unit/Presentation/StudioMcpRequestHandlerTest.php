<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\UriFactory;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\NotFoundException;
use Presentation\Middlewares\ExceptionMiddleware;
use Presentation\RequestHandlers\Api\Ai\ImagesApi;
use Presentation\RequestHandlers\Api\Ai\VideoApi;
use Presentation\RequestHandlers\Api\Library\ReadItemRequestHandler;
use Presentation\RequestHandlers\Api\StudioMcp\StudioMcpRequestHandler;
use Presentation\Response\JsonResponse;
use Presentation\Services\StudioModels;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;
use ReflectionClass;
use User\Domain\Entities\UserEntity;

/** The studios' MCP endpoint speaks the protocol and hands each tool to the studio's own handler. */
final class StudioMcpRequestHandlerTest extends TestCase
{
    private VideoApi $videos;
    private ReadItemRequestHandler $items;

    public function testItAnswersTheHandshakeAndListsItsTools(): void
    {
        self::assertSame('Portia Studios', $this->rpc('initialize')['result']['serverInfo']['name']);
        self::assertSame(
            ['list_models', 'create_image', 'create_video', 'get_creation'],
            array_column($this->rpc('tools/list')['result']['tools'], 'name'),
        );
        self::assertSame(-32601, $this->rpc('resources/list')['error']['code']);
    }

    public function testANotificationIsAcceptedAndAGetIsRefused(): void
    {
        $handler = $this->handler();
        $notification = (new ServerRequest(method: 'POST'))->withParsedBody((object) ['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);

        self::assertSame(202, $handler->handle($notification)->getStatusCode());
        self::assertSame(405, $handler->handle(new ServerRequest(method: 'GET'))->getStatusCode());
    }

    public function testCreateVideoPostsWhatTheStudioPageWouldAndKeepsTheUsefulFields(): void
    {
        $handler = $this->handler();
        $posted = null;
        $this->videos->method('handle')->willReturnCallback(function (ServerRequestInterface $request) use (&$posted) {
            $posted = (array) $request->getParsedBody();

            return new JsonResponse(['object' => 'video', 'id' => 'v1', 'state' => 1, 'cost' => 770, 'params' => ['secret' => 'x'], 'output_file' => null]);
        });

        $result = $this->rpc('tools/call', ['name' => 'create_video', 'arguments' => [
            'model' => 'grok-imagine-video-1.5',
            'prompt' => 'a cat',
            'settings' => ['duration' => 5, 'model' => 'ignored'],
            'image_ids' => ['a', 'b'],
        ]], $handler)['result'];

        self::assertSame(
            ['model' => 'grok-imagine-video-1.5', 'prompt' => 'a cat', 'duration' => 5, 'frame_library_item_ids' => ['a', 'b']],
            $posted,
        );
        self::assertFalse($result['isError']);
        self::assertSame(
            ['id' => 'v1', 'type' => 'video', 'state' => 1, 'credits' => 770],
            json_decode($result['content'][0]['text'], true),
        );
    }

    public function testARefusalOfTheStudioBecomesAToolErrorTheModelCanRead(): void
    {
        $handler = $this->handler();
        $this->items->method('handle')->willThrowException(new NotFoundException(param: 'id'));

        $result = $this->rpc('tools/call', ['name' => 'get_creation', 'arguments' => ['id' => '01a0d4e9-fa3b-7000-8000-000000000000']], $handler)['result'];

        self::assertTrue($result['isError']);
        self::assertSame('id', json_decode($result['content'][0]['text'], true)['param']);
        self::assertTrue($this->rpc('tools/call', ['name' => 'get_creation', 'arguments' => ['id' => 'nope']])['result']['isError']);
    }

    public function testAStepReallyDoneIsTickedOnceInTheGuide(): void
    {
        $preferences = new \User\Domain\ValueObjects\Preferences(['studio_mcp' => ['connected']]);
        $user = $this->createMock(UserEntity::class);
        $user->method('getPreferences')->willReturnCallback(function () use (&$preferences) { return $preferences; });
        $user->expects(self::once())->method('setPreferences')->willReturnCallback(function (array $patch) use (&$preferences, $user) {
            $preferences = $preferences->mergeWith(new \User\Domain\ValueObjects\Preferences($patch));

            return $user;
        });
        $handler = $this->handler();
        $this->videos->method('handle')->willReturn(new JsonResponse(['object' => 'video', 'id' => 'v1']));
        $create = ['name' => 'create_video', 'arguments' => ['model' => 'm', 'prompt' => 'p']];

        $this->rpc('initialize', [], $handler, $user); // already ticked
        $this->rpc('tools/call', $create, $handler, $user);
        $this->rpc('tools/call', $create, $handler, $user);

        self::assertSame(['connected', 'created'], $preferences->studioMcp);
    }

    private function rpc(string $method, array $params = [], ?StudioMcpRequestHandler $handler = null, ?UserEntity $user = null): array
    {
        $request = (new ServerRequest(method: 'POST'))
            ->withAttribute(UserEntity::class, $user)
            ->withParsedBody(json_decode(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params])));

        return json_decode((string) ($handler ?? $this->handler())->handle($request)->getBody(), true);
    }

    private function handler(): StudioMcpRequestHandler
    {
        return new StudioMcpRequestHandler(
            // Final, and only list_models reads it.
            (new ReflectionClass(StudioModels::class))->newInstanceWithoutConstructor(),
            $this->createMock(ImagesApi::class),
            $this->videos = $this->createMock(VideoApi::class),
            $this->items = $this->createMock(ReadItemRequestHandler::class),
            new ExceptionMiddleware(new UriFactory(), new NullLogger(), false),
            $this->createMock(\Doctrine\ORM\EntityManagerInterface::class),
        );
    }
}
