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
use Presentation\RequestHandlers\Api\Library\ListItemsRequestHandler;
use Presentation\RequestHandlers\Api\StudioMcp\StudioMcpRequestHandler;
use Presentation\RequestHandlers\Api\StudioMcp\UploadTicket;
use Presentation\Security\CanonicalPublicUrl;
use Psr\Container\ContainerInterface;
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
    private ListItemsRequestHandler $library;

    public function testListCreationsAsksTheLibraryAndKeepsWhatHelpsToChoose(): void
    {
        $handler = $this->handler();
        $asked = null;
        $this->library->method('handle')->willReturnCallback(function (ServerRequestInterface $request) use (&$asked) {
            $asked = [$request->getAttribute('type'), $request->getQueryParams()];

            return new JsonResponse(['object' => 'list', 'data' => [
                ['object' => 'image', 'id' => 'i1', 'title' => 'Logo', 'params' => ['prompt' => 'a logo'], 'output_file' => ['url' => 'https://cdn.test/i1.png']],
            ]]);
        });

        $result = $this->rpc('tools/call', ['name' => 'list_creations', 'arguments' => ['type' => 'image', 'query' => 'logo', 'limit' => 500]], $handler)['result'];

        self::assertSame(['images', ['query' => 'logo', 'limit' => 50, 'sort' => 'created_at:desc']], $asked);
        self::assertSame(
            [['id' => 'i1', 'type' => 'image', 'title' => 'Logo', 'prompt' => 'a logo', 'url' => 'https://cdn.test/i1.png']],
            json_decode($result['content'][0]['text'], true),
        );
    }

    public function testItAnswersTheHandshakeAndListsItsTools(): void
    {
        self::assertSame('Portia Studios', $this->rpc('initialize')['result']['serverInfo']['name']);
        self::assertSame(
            ['list_models', 'create_image', 'create_video', 'list_creations', 'upload_file', 'find_data', 'read_data', 'get_creation'],
            array_column($this->rpc('tools/list')['result']['tools'], 'name'),
        );
        self::assertSame(-32601, $this->rpc('resources/list')['error']['code']);
    }

    public function testAnUploadTicketOpensOnlyUntilItExpiresAndOnlyAsIssued(): void
    {
        $_ENV['JWT_TOKEN'] = $_SERVER['JWT_TOKEN'] = 'unit-test-secret';
        putenv('JWT_TOKEN=unit-test-secret');
        $ticket = UploadTicket::issue('user-1', 'workspace-1', 1000);

        self::assertSame(['user' => 'user-1', 'workspace' => 'workspace-1'], UploadTicket::verify($ticket, 1000 + UploadTicket::LIFETIME));
        self::assertNull(UploadTicket::verify($ticket, 1001 + UploadTicket::LIFETIME));
        // Another person's id under the same signature opens nothing.
        $forged = rtrim(strtr(base64_encode('user-2.workspace-1.' . (1000 + UploadTicket::LIFETIME)), '+/', '-_'), '=');
        self::assertNull(UploadTicket::verify(substr($ticket, 0, 64) . $forged, 1000));
        self::assertStringNotContainsString('.', $ticket);
        self::assertNull(UploadTicket::verify('nonsense', 1000));
    }

    public function testReadDataOnlyReadsUnderTheApiAndNeverItself(): void
    {
        foreach (['/admin/api/users', '/api/../admin/api/users', '/api/mcp/studios', 'https://elsewhere.test/api/x', '/api/x?y=1'] as $path) {
            $result = $this->rpc('tools/call', ['name' => 'read_data', 'arguments' => ['path' => $path]])['result'];
            self::assertTrue($result['isError'], $path);
        }
    }

    public function testFindDataSearchesTheReadableAddresses(): void
    {
        $found = json_decode($this->rpc('tools/call', ['name' => 'find_data', 'arguments' => ['query' => 'work folders']])['result']['content'][0]['text'], true);

        // Words match the path too: "work" also finds the workspaces' folder addresses (SharePoint filing).
        $paths = array_column($found, 'path');
        self::assertContains('/api/work-folders', $paths);
        foreach ($paths as $path) {
            self::assertStringContainsString('folders', $path);
        }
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

    public function testCreateVideoNeverPassesRolesAndItsDescriptionDoesNotPromiseAStartImage(): void
    {
        $handler = $this->handler();
        $posted = null;
        $this->videos->method('handle')->willReturnCallback(function (ServerRequestInterface $request) use (&$posted) {
            $posted = (array) $request->getParsedBody();

            return new JsonResponse(['object' => 'video', 'id' => 'v1']);
        });

        // A client that tries to give roles: they are not part of the tool, nothing passes them on.
        $this->rpc('tools/call', ['name' => 'create_video', 'arguments' => [
            'model' => 'bytedance/seedance-2.5',
            'prompt' => 'a cat',
            'image_ids' => ['a', 'b', 'c'],
            'frame_roles' => ['start', 'end', 'reference'],
        ]], $handler);

        self::assertArrayNotHasKey('frame_roles', $posted);
        self::assertSame(['a', 'b', 'c'], $posted['frame_library_item_ids']);

        // `settings` is copied into the posted body: roles given there are left out too, in both spellings.
        $this->rpc('tools/call', ['name' => 'create_video', 'arguments' => [
            'model' => 'bytedance/seedance-2.5',
            'prompt' => 'a cat',
            'image_ids' => ['a'],
            'settings' => ['duration' => 5, 'frame_roles' => ['start'], 'frame_roles[]' => ['start']],
        ]], $handler);

        self::assertArrayNotHasKey('frame_roles', $posted);
        self::assertArrayNotHasKey('frame_roles[]', $posted);
        self::assertSame(5, $posted['duration']);

        $tool = array_values(array_filter(
            $this->rpc('tools/list')['result']['tools'],
            static fn (array $tool): bool => $tool['name'] === 'create_video'
        ))[0];
        $description = $tool['inputSchema']['properties']['image_ids']['description'];

        self::assertStringNotContainsString('first = start image', $description);
        self::assertStringContainsString('references', $description);
        self::assertStringContainsString('start image is lost', $description);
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
            $this->library = $this->createMock(ListItemsRequestHandler::class),
            new CanonicalPublicUrl('portia.test'),
            $this->createMock(ContainerInterface::class),
            dirname(__DIR__, 3),
        );
    }
}
