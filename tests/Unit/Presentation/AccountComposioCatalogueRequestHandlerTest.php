<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Billing\Domain\Entities\PlanSnapshotEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\PlanConfig;
use Composio\Application\ComposioConnectionService;
use Composio\Application\ComposioToolkits;
use Composio\Domain\Entities\ComposioConnectionEntity;
use Composio\Domain\Repositories\ComposioConnectionRepositoryInterface;
use Composio\Infrastructure\Http\ComposioAccounts;
use Composio\Infrastructure\Http\ComposioClient;
use Composio\Infrastructure\Http\ComposioToolkitDirectory;
use Doctrine\ORM\EntityManagerInterface;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Account\ComposioCatalogueRequestHandler;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class AccountComposioCatalogueRequestHandlerTest extends TestCase
{
    public function testReturnsForbiddenWhenWorkspacePlanExcludesComposio(): void
    {
        $handler = $this->handler(
            toolkits: new ComposioToolkits(null, 'ak_live'),
            response: [200, ['items' => []]],
        );

        $response = $handler->handle($this->request(granted: false));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(['code' => 'composio_not_granted'], json_decode((string) $response->getBody(), true));
    }

    public function testReturnsEmptyPageWhenOpenAllIsDisabled(): void
    {
        $handler = $this->handler(
            toolkits: new ComposioToolkits(['gmail' => ['mode' => 'read']], 'ak_live', false),
            response: [200, ['items' => [['slug' => 'notion', 'name' => 'Notion']]]],
        );

        $response = $handler->handle($this->request(granted: true));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['items' => [], 'next_cursor' => null, 'total' => 0],
            json_decode((string) $response->getBody(), true),
        );
    }

    public function testFiltersDisabledAndNoAuthToolkitsAndAnnotatesConnectionsAndWrites(): void
    {
        $connected = $this->connected('gmail');
        $handler = $this->handler(
            toolkits: new ComposioToolkits(
                [
                    'blocked_app' => ['mode' => 'off'],
                    'slack' => ['mode' => 'read'],
                ],
                'ak_live',
            ),
            response: [200, [
                'items' => [
                    [
                        'slug' => 'GMAIL',
                        'name' => 'Gmail',
                        'no_auth' => false,
                        'meta' => [
                            'description' => 'Email by Google',
                            'logo' => 'https://logos.composio.dev/api/gmail',
                            'categories' => [['name' => 'Email']],
                            'tools_count' => 42,
                        ],
                    ],
                    [
                        'slug' => 'slack',
                        'name' => 'Slack',
                        'no_auth' => false,
                        'meta' => ['description' => 'Team chat'],
                    ],
                    [
                        'slug' => 'blocked_app',
                        'name' => 'Blocked',
                        'no_auth' => false,
                        'meta' => ['description' => 'Disabled by admin'],
                    ],
                    [
                        'slug' => 'weather_public',
                        'name' => 'Weather',
                        'no_auth' => true,
                        'meta' => ['description' => 'No OAuth'],
                    ],
                ],
                'next_cursor' => 'cur_2',
                'total_items' => 1500,
            ]],
            connections: [$connected],
        );

        $response = $handler->handle($this->request(granted: true, writes: true, query: ['category' => 'email']));
        $payload = json_decode((string) $response->getBody(), true);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('private, no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame(['gmail', 'slack'], array_column($payload['items'], 'slug'));
        self::assertSame('cur_2', $payload['next_cursor']);
        self::assertSame(1500, $payload['total']);

        self::assertTrue($payload['items'][0]['connected']);
        self::assertTrue($payload['items'][0]['writes']);
        self::assertTrue($payload['items'][0]['configured']);
        self::assertFalse($payload['items'][1]['connected']);
        self::assertFalse($payload['items'][1]['writes']);
    }

    public function testReturnsBadGatewayWhenComposioCatalogueIsUnavailable(): void
    {
        $handler = $this->handler(
            toolkits: new ComposioToolkits(null, 'ak_live'),
            response: [503, ['error' => ['message' => 'Down']]],
        );

        $response = $handler->handle($this->request(granted: true));

        self::assertSame(502, $response->getStatusCode());
        self::assertSame(['code' => 'composio_unavailable'], json_decode((string) $response->getBody(), true));
    }

    /**
     * @param array{0:int,1:array<string,mixed>} $response
     * @param list<ComposioConnectionEntity> $connections
     */
    private function handler(
        ComposioToolkits $toolkits,
        array $response,
        array $connections = [],
    ): ComposioCatalogueRequestHandler {
        $transport = $this->createMock(ClientInterface::class);
        $transport->method('sendRequest')->willReturnCallback(
            static function (RequestInterface $request) use ($response): ResponseInterface {
                [$status, $body] = $response;
                $res = new Response('php://memory', $status);
                $res->getBody()->write((string) json_encode($body));
                $res->getBody()->rewind();

                return $res;
            }
        );

        $client = new ComposioClient($transport, new RequestFactory(), new StreamFactory(), 'ak_live');
        $directory = new ComposioToolkitDirectory($client);
        $repository = $this->createMock(ComposioConnectionRepositoryInterface::class);
        $repository->method('listForUser')->willReturn($connections);

        $service = new ComposioConnectionService(
            new ComposioAccounts($client),
            $repository,
            $toolkits,
            $directory,
            $this->createMock(EntityManagerInterface::class),
        );

        return new ComposioCatalogueRequestHandler($service, $toolkits, $directory, $repository);
    }

    /** @param array<string,string> $query */
    private function request(bool $granted, bool $writes = true, array $query = []): ServerRequest
    {
        $plan = $this->createMock(PlanSnapshotEntity::class);
        $plan->method('getConfig')->willReturn(new PlanConfig([
            'tools' => ['composio' => $granted, 'composio_write' => $writes],
        ]));
        $subscription = $this->createMock(SubscriptionEntity::class);
        $subscription->method('getPlan')->willReturn($plan);

        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->method('getId')->willReturn(new Id('018f2c11-1111-7000-8000-000000000000'));
        $workspace->method('getSubscription')->willReturn($subscription);

        $user = $this->createMock(UserEntity::class);
        $user->method('getId')->willReturn(new Id('018f2c11-0000-7000-8000-000000000000'));
        $user->method('getCurrentWorkspace')->willReturn($workspace);

        return (new ServerRequest())
            ->withAttribute(UserEntity::class, $user)
            ->withQueryParams($query);
    }

    private function connected(string $toolkit): ComposioConnectionEntity
    {
        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->method('hasUser')->willReturn(true);
        $connection = new ComposioConnectionEntity($workspace, $this->createMock(UserEntity::class), $toolkit);
        $connection->activate('ca_' . $toolkit);

        return $connection;
    }
}
