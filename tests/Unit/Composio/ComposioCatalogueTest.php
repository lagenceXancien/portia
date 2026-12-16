<?php

declare(strict_types=1);

namespace Tests\Unit\Composio;

use Composio\Application\ComposioAuthConfigRequiredException;
use Composio\Application\ComposioRequestException;
use Composio\Infrastructure\Http\ComposioClient;
use Composio\Infrastructure\Http\ComposioToolkitDirectory;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\SimpleCache\CacheInterface;

/** The catalogue as the administration browses it, on the shapes read from the live service. */
final class ComposioCatalogueTest extends TestCase
{
    /** @var list<string> */
    private array $queries = [];

    /** @var list<string> */
    private array $requests = [];

    /** @var list<mixed> */
    private array $bodies = [];

    public function testASearchReturnsReadableToolkitsAndSkipsDeprecatedOnes(): void
    {
        $directory = new ComposioToolkitDirectory($this->client([
            'items' => [
                ['slug' => 'GMAIL', 'name' => 'Gmail', 'no_auth' => false, 'composio_managed_auth_schemes' => ['OAUTH2'],
                    'meta' => ['description' => 'Mail by Google', 'logo' => 'https://logos.composio.dev/api/gmail', 'tools_count' => 61, 'categories' => [['name' => 'Email']]]],
                ['slug' => 'oldmail', 'name' => 'Old mail', 'deprecated' => ['is_deprecated' => true], 'meta' => []],
                ['slug' => 'evil', 'name' => 'Evil', 'meta' => ['logo' => 'https://attacker.example/x.svg']],
            ],
            'next_cursor' => 'abc',
            'total_items' => 1562,
        ]));

        $page = $directory->search('  mail ', null);

        self::assertSame('limit=24&search=mail', $this->queries[0]);
        self::assertSame(1562, $page['total']);
        self::assertSame('abc', $page['next_cursor']);
        self::assertSame(['gmail', 'evil'], array_column($page['items'], 'slug'));
        self::assertSame(['slug' => 'gmail', 'name' => 'Gmail', 'description' => 'Mail by Google', 'logo' => 'https://logos.composio.dev/api/gmail',
            'category' => 'Email', 'actions' => 61, 'managed' => true, 'no_auth' => false], $page['items'][0]);
        // Only Composio's logo host is ever put in an <img>.
        self::assertNull($page['items'][1]['logo']);
    }

    public function testTheNextPageFollowsTheCursor(): void
    {
        $directory = new ComposioToolkitDirectory($this->client(['items' => []]));

        $page = $directory->search('', 'next page');

        self::assertSame('limit=24&sort_by=usage&cursor=next%20page', $this->queries[0]);
        self::assertNull($page['next_cursor']);
    }

    public function testASearchTooShortForComposioAsksNothing(): void
    {
        $page = (new ComposioToolkitDirectory($this->client(['items' => [['slug' => 'x']]])))->search('no');

        self::assertSame([], $page['items']);
        self::assertSame([], $this->queries);
    }

    public function testAShelfIsACategoryMostUsedFirst(): void
    {
        (new ComposioToolkitDirectory($this->client(['items' => []])))->search('', null, 'scheduling-&-booking');

        self::assertSame('limit=24&sort_by=usage&category=scheduling-%26-booking', $this->queries[0]);
    }

    public function testAnEnabledAuthConfigurationComesFirst(): void
    {
        $directory = new ComposioToolkitDirectory($this->client(['items' => [
            ['id' => 'ac_old', 'name' => 'Old', 'status' => 'DISABLED'],
            ['id' => 'ac_live', 'name' => 'Live', 'status' => 'ENABLED', 'is_composio_managed' => true],
        ]]));

        $configs = $directory->authConfigs('GMAIL');

        self::assertSame('limit=20&toolkit_slug=gmail', $this->queries[0]);
        self::assertSame(['ac_live', 'ac_old'], array_column($configs, 'id'));
        self::assertTrue($configs[0]['managed']);
    }

    public function testComposioCreatesItsManagedAuthConfiguration(): void
    {
        $directory = new ComposioToolkitDirectory($this->client(['toolkit' => ['slug' => 'notion'], 'auth_config' => ['id' => 'ac_new', 'is_composio_managed' => true]]));

        self::assertSame('ac_new', $directory->createManagedAuthConfig(' Notion '));
        self::assertSame('POST /api/v3/auth_configs', $this->requests[0]);
        self::assertSame(['toolkit' => ['slug' => 'notion'], 'auth_config' => ['type' => 'use_composio_managed_auth']], $this->bodies[0]);
    }

    public function testAnAnswerWithoutAnIdIsAFailure(): void
    {
        $this->expectException(\RuntimeException::class);
        (new ComposioToolkitDirectory($this->client(['auth_config' => []])))->createManagedAuthConfig('notion');
    }

    public function testResolveAuthConfigReusesExistingEnabledConfigAndCachesIt(): void
    {
        $store = [];
        $cache = $this->arrayCache($store);
        $directory = new ComposioToolkitDirectory($this->sequenceClient([
            [200, ['items' => [
                ['id' => 'ac_old', 'status' => 'DISABLED'],
                ['id' => 'ac_live', 'status' => 'ENABLED', 'is_composio_managed' => true],
            ]]],
        ]), $cache);

        self::assertSame('ac_live', $directory->resolveAuthConfig('GMAIL'));
        self::assertSame('ac_live', $directory->resolveAuthConfig('gmail'));
        self::assertCount(1, $this->requests, 'Second lookup must come from cache.');
    }

    public function testResolveAuthConfigCreatesManagedConfigWhenNoneEnabled(): void
    {
        $store = [];
        $directory = new ComposioToolkitDirectory($this->sequenceClient([
            [200, ['items' => [['id' => 'ac_old', 'status' => 'DISABLED']]]],
            [200, ['auth_config' => ['id' => 'ac_created']]],
        ]), $this->arrayCache($store));

        self::assertSame('ac_created', $directory->resolveAuthConfig('notion'));
        self::assertSame(['GET /api/v3.1/auth_configs', 'POST /api/v3/auth_configs'], $this->requests);
        self::assertSame('ac_created', $store['composio.auth_config.notion'] ?? null);
    }

    public function testResolveAuthConfigRecoversFromConcurrentCreationConflict(): void
    {
        $directory = new ComposioToolkitDirectory($this->sequenceClient([
            [200, ['items' => []]],
            [409, ['error' => ['message' => 'Already exists']]],
            [200, ['items' => [['id' => 'ac_raced', 'status' => 'ENABLED']]]],
        ]));

        self::assertSame('ac_raced', $directory->resolveAuthConfig('slack'));
    }

    public function testResolveAuthConfigThrowsAuthConfigRequiredWhenComposioCannotManageIt(): void
    {
        $directory = new ComposioToolkitDirectory($this->sequenceClient([
            [200, ['items' => []]],
            [400, ['error' => ['message' => 'Managed auth not supported for this toolkit']]],
            [200, ['items' => []]],
        ]));

        $this->expectException(ComposioAuthConfigRequiredException::class);
        $directory->resolveAuthConfig('custom_oauth_app');
    }

    public function testResolveAuthConfigRethrowsTransientServerError(): void
    {
        $directory = new ComposioToolkitDirectory($this->sequenceClient([
            [200, ['items' => []]],
            [502, ['error' => ['message' => 'Bad gateway']]],
        ]));

        $this->expectException(ComposioRequestException::class);
        $directory->resolveAuthConfig('notion');
    }

    /** @param array<string,mixed> $body */
    private function client(array $body): ComposioClient
    {
        $transport = $this->createMock(ClientInterface::class);
        $transport->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request) use ($body): ResponseInterface {
                $this->queries[] = $request->getUri()->getQuery();
                $this->requests[] = $request->getMethod() . ' ' . $request->getUri()->getPath();
                $this->bodies[] = json_decode((string) $request->getBody(), true);
                $response = new Response('php://memory', 200);
                $response->getBody()->write((string) json_encode($body));
                $response->getBody()->rewind();

                return $response;
            }
        );

        return new ComposioClient($transport, new RequestFactory(), new StreamFactory(), 'secret-key');
    }

    /** @param list<array{0:int,1:array<string,mixed>}> $responses */
    private function sequenceClient(array $responses): ComposioClient
    {
        $index = 0;
        $transport = $this->createMock(ClientInterface::class);
        $transport->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request) use ($responses, &$index): ResponseInterface {
                $this->queries[] = $request->getUri()->getQuery();
                $this->requests[] = $request->getMethod() . ' ' . $request->getUri()->getPath();
                $this->bodies[] = json_decode((string) $request->getBody(), true);
                [$status, $body] = $responses[$index++] ?? [500, []];
                $response = new Response('php://memory', $status);
                $response->getBody()->write((string) json_encode($body));
                $response->getBody()->rewind();

                return $response;
            }
        );

        return new ComposioClient($transport, new RequestFactory(), new StreamFactory(), 'secret-key');
    }

    /** @param array<string,mixed> $store */
    private function arrayCache(array &$store): CacheInterface
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('get')->willReturnCallback(
            static function (string $key, mixed $default = null) use (&$store): mixed {
                return $store[$key] ?? $default;
            }
        );
        $cache->method('set')->willReturnCallback(
            static function (string $key, mixed $value) use (&$store): bool {
                $store[$key] = $value;

                return true;
            }
        );

        return $cache;
    }
}
