<?php

declare(strict_types=1);

namespace Tests\Unit\Composio;

use Composio\Application\ComposioAuthConfigRequiredException;
use Composio\Application\ComposioConnectionService;
use Composio\Application\ComposioToolkits;
use Composio\Domain\Entities\ComposioConnectionEntity;
use Composio\Domain\Repositories\ComposioConnectionRepositoryInterface;
use Composio\Infrastructure\Http\ComposioAccounts;
use Composio\Infrastructure\Http\ComposioClient;
use Composio\Infrastructure\Http\ComposioToolkitDirectory;
use Billing\Domain\Entities\PlanSnapshotEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\PlanConfig;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Driven through a real ComposioAccounts on a scripted transport: the request
 * shapes are the part that has never met the live service, so a test that
 * doubled them would only be testing the double.
 */
final class ComposioConnectionServiceTest extends TestCase
{
    /** @var list<string> */
    private array $calls = [];

    /** @var list<ComposioConnectionEntity> */
    private array $stored = [];

    private ?UserEntity $user = null;

    private ?WorkspaceEntity $workspace = null;

    public function testAClosedToolkitCannotBeConnected(): void
    {
        $service = $this->service([], toolkits: []);

        $this->expectException(DomainException::class);
        $service->start($this->user(), $this->workspace(), 'gmail', 'https://app.test/retour');
    }

    /**
     * The screen hides the button, but the address is guessable — and what is
     * on the other side is a real mailbox handed to an assistant that the
     * tool layer would never let touch it.
     */
    public function testAPlanWithoutConnectedToolsCannotConnectAnything(): void
    {
        $service = $this->service([]);

        $this->expectException(DomainException::class);
        $service->start(
            $this->user(),
            $this->mockWorkspace(granted: false),
            'gmail',
            'https://app.test/retour',
        );
    }

    public function testStartingCreatesAPendingConnectionAndReturnsTheHostedLink(): void
    {
        $service = $this->service([
            'POST /api/v3.1/connected_accounts/link' => [200, [
                'redirect_url' => 'https://auth.composio.dev/s/abc',
                'id' => 'ca_gmail',
            ]],
        ]);

        $url = $service->start($this->user(), $this->workspace(), 'gmail', 'https://app.test/retour');

        $this->assertSame('https://auth.composio.dev/s/abc', $url);
        $this->assertCount(1, $this->stored);
        $this->assertSame('gmail', $this->stored[0]->getToolkit());
        $this->assertSame('ca_gmail', $this->stored[0]->getConnectedAccountId());
        // An account exists, but nobody has consented yet.
        $this->assertFalse($this->stored[0]->isUsable());
    }

    public function testComingBackIsNotEnoughOnItsOwn(): void
    {
        $service = $this->service([
            'POST /api/v3.1/connected_accounts/link' => [200, [
                'redirect_url' => 'https://auth.composio.dev/s/abc',
                'id' => 'ca_gmail',
            ]],
            'GET /api/v3.1/connected_accounts/ca_gmail' => [200, [
                'id' => 'ca_gmail',
                'status' => 'FAILED',
            ]],
        ]);

        $service->start($this->user(), $this->workspace(), 'gmail', 'https://app.test/retour');

        $this->assertFalse($service->complete($this->user(), $this->workspace(), 'gmail'));
        $this->assertFalse($this->stored[0]->isUsable());
    }

    public function testAnAuthorizedAccountBecomesUsable(): void
    {
        $service = $this->service([
            'POST /api/v3.1/connected_accounts/link' => [200, [
                'redirect_url' => 'https://auth.composio.dev/s/abc',
                'id' => 'ca_gmail',
            ]],
            'GET /api/v3.1/connected_accounts/ca_gmail' => [200, [
                'id' => 'ca_gmail',
                'status' => 'ACTIVE',
            ]],
        ]);

        $service->start($this->user(), $this->workspace(), 'gmail', 'https://app.test/retour');

        $this->assertTrue($service->complete($this->user(), $this->workspace(), 'gmail'));
        $this->assertTrue($this->stored[0]->isUsable());
    }

    /** Nothing to complete means nothing was started: never invent a link. */
    public function testCompletingWithoutHavingStartedConnectsNothing(): void
    {
        $service = $this->service([]);

        $this->assertFalse($service->complete($this->user(), $this->workspace(), 'gmail'));
        $this->assertSame([], $this->calls);
    }

    /**
     * Closing Composio's page and trying again is the ordinary case, not an
     * edge one: it has to work every time, not once.
     */
    public function testAFailedAttemptCanBeRetried(): void
    {
        $service = $this->service([
            'POST /api/v3.1/connected_accounts/link' => [200, [
                'redirect_url' => 'https://auth.composio.dev/s/abc',
                'id' => 'ca_gmail',
            ]],
            'GET /api/v3.1/connected_accounts/ca_gmail' => [200, [
                'id' => 'ca_gmail',
                'status' => 'FAILED',
            ]],
        ]);

        $service->start($this->user(), $this->workspace(), 'gmail', 'https://app.test/retour');
        $service->complete($this->user(), $this->workspace(), 'gmail');

        $url = $service->start($this->user(), $this->workspace(), 'gmail', 'https://app.test/retour');

        $this->assertSame('https://auth.composio.dev/s/abc', $url);
        $this->assertCount(1, $this->stored, 'The same row is reused, not duplicated.');
    }

    /**
     * Reconnecting something already connected replaces a live credential:
     * the old one has to be revoked, or it stays alive at Composio with
     * nothing here able to name it again.
     */
    public function testReconnectingAnActiveToolkitRevokesTheOldAccountFirst(): void
    {
        $service = $this->service([
            'POST /api/v3.1/connected_accounts/link' => [200, [
                'redirect_url' => 'https://auth.composio.dev/s/abc',
                'id' => 'ca_gmail',
            ]],
            'GET /api/v3.1/connected_accounts/ca_gmail' => [200, [
                'id' => 'ca_gmail',
                'status' => 'ACTIVE',
            ]],
            'DELETE /api/v3.1/connected_accounts/ca_gmail' => [204, []],
        ]);

        $service->start($this->user(), $this->workspace(), 'gmail', 'https://app.test/retour');
        $service->complete($this->user(), $this->workspace(), 'gmail');

        $before = count($this->calls);
        $service->start($this->user(), $this->workspace(), 'gmail', 'https://app.test/retour');

        $this->assertSame(
            ['DELETE /api/v3.1/connected_accounts/ca_gmail'],
            array_slice($this->calls, $before, 1),
            'The revocation comes before anything else.',
        );
        $this->assertCount(1, $this->stored);
        $this->assertFalse($this->stored[0]->isUsable(), 'The fresh row is pending again.');
    }

    public function testDisconnectingRevokesBeforeDroppingTheRow(): void
    {
        $service = $this->service([
            'POST /api/v3.1/connected_accounts/link' => [200, [
                'redirect_url' => 'https://auth.composio.dev/s/abc',
                'id' => 'ca_gmail',
            ]],
            'GET /api/v3.1/connected_accounts/ca_gmail' => [200, [
                'id' => 'ca_gmail',
                'status' => 'ACTIVE',
            ]],
            'DELETE /api/v3.1/connected_accounts/ca_gmail' => [204, []],
        ]);

        $service->start($this->user(), $this->workspace(), 'gmail', 'https://app.test/retour');
        $service->complete($this->user(), $this->workspace(), 'gmail');
        $service->disconnect($this->user(), $this->workspace(), 'gmail');

        $this->assertContains('DELETE /api/v3.1/connected_accounts/ca_gmail', $this->calls);
        $this->assertSame([], $this->stored, 'The row is dropped only after the revocation.');
    }

    public function testTheOverviewListsEveryOpenToolkitConnectedOrNot(): void
    {
        $service = $this->service([], toolkits: ['gmail' => ['mode' => 'read'], 'slack' => ['mode' => 'read']]);

        $rows = $service->overview($this->user(), $this->workspace());

        $this->assertSame(['gmail', 'slack'], array_column($rows, 'slug'));
        $this->assertSame([false, false], array_column($rows, 'connected'));
    }

    public function testTheInvitationNamesTheNewestFourNotYetConnected(): void
    {
        $open = static fn (string $name): array => ['mode' => 'read', 'auth_config_id' => 'ac_' . $name, 'name' => ucfirst($name),
            'logo' => 'https://logos.composio.dev/api/' . $name, 'description' => $name . ' tools'];
        $service = $this->service([], toolkits: [
            'gmail' => $open('gmail'), 'slack' => $open('slack'), 'notion' => $open('notion'),
            'linear' => ['mode' => 'read'], // no auth configuration: nobody can connect it
            'github' => $open('github'), 'jira' => $open('jira'), 'asana' => $open('asana'),
        ]);

        $invitation = $service->suggestions($this->user(), $this->workspace(), 4);

        $this->assertSame(['asana', 'jira', 'github', 'notion'], array_column($invitation['items'], 'slug'));
        $this->assertSame('Asana', $invitation['items'][0]['label']);
        $this->assertTrue($invitation['more']);
        // Everything came from what the catalogue stored: Composio was never asked.
        $this->assertSame([], $this->calls);
    }

    public function testOpenAllModeResolvesManagedAuthConfigOnDemandWhenStarting(): void
    {
        $service = $this->service(
            [
                'GET /api/v3.1/auth_configs' => [200, ['items' => []]],
                'POST /api/v3/auth_configs' => [200, ['auth_config' => ['id' => 'ac_managed_notion']]],
                'POST /api/v3.1/connected_accounts/link' => [200, [
                    'redirect_url' => 'https://auth.composio.dev/s/notion',
                    'id' => 'ca_notion',
                ]],
            ],
            toolkits: [],
            apiKey: 'ak_live',
        );

        $url = $service->start($this->user(), $this->workspace(), 'notion', 'https://app.test/retour');

        self::assertSame('https://auth.composio.dev/s/notion', $url);
        self::assertSame([
            'GET /api/v3.1/auth_configs',
            'POST /api/v3/auth_configs',
            'POST /api/v3.1/connected_accounts/link',
        ], $this->calls);
        self::assertCount(1, $this->stored);
        self::assertSame('notion', $this->stored[0]->getToolkit());
    }

    public function testActiveConnectionIsPreservedIfAuthConfigResolutionFails(): void
    {
        $existing = new ComposioConnectionEntity($this->workspace(), $this->user(), 'custom_app');
        $existing->activate('ca_live_custom');
        $this->stored = [$existing];

        $service = $this->service(
            [
                'GET /api/v3.1/auth_configs' => [200, ['items' => []]],
                'POST /api/v3/auth_configs' => [422, ['error' => ['message' => 'Custom OAuth required']]],
            ],
            toolkits: [],
            apiKey: 'ak_live',
        );

        try {
            $service->start($this->user(), $this->workspace(), 'custom_app', 'https://app.test/retour');
            self::fail('Expected ComposioAuthConfigRequiredException.');
        } catch (ComposioAuthConfigRequiredException) {
            self::assertNotContains('DELETE /api/v3.1/connected_accounts/ca_live_custom', $this->calls);
            self::assertCount(1, $this->stored);
            self::assertTrue($this->stored[0]->isUsable());
        }
    }

    public function testOpenAllModeOverviewIncludesConnectedAppsAndSuggestionsFallBackToCatalogue(): void
    {
        $existing = new ComposioConnectionEntity($this->workspace(), $this->user(), 'notion');
        $existing->activate('ca_notion');
        $this->stored = [$existing];

        $service = $this->service(
            [
                'GET /api/v3.1/toolkits/notion' => [200, [
                    'name' => 'Notion',
                    'meta' => ['description' => 'Docs & wikis', 'logo' => 'https://logos.composio.dev/api/notion'],
                ]],
                'GET /api/v3.1/toolkits' => [200, [
                    'items' => [
                        ['slug' => 'notion', 'name' => 'Notion', 'no_auth' => false, 'meta' => []],
                        ['slug' => 'blocked', 'name' => 'Blocked', 'no_auth' => false, 'meta' => []],
                        ['slug' => 'public_only', 'name' => 'Public', 'no_auth' => true, 'meta' => []],
                        ['slug' => 'gmail', 'name' => 'Gmail', 'no_auth' => false,
                            'meta' => ['logo' => 'https://logos.composio.dev/api/gmail']],
                        ['slug' => 'slack', 'name' => 'Slack', 'no_auth' => false, 'meta' => []],
                    ],
                ]],
            ],
            toolkits: ['blocked' => ['mode' => 'off']],
            apiKey: 'ak_live',
        );

        $rows = $service->overview($this->user(), $this->workspace());
        self::assertSame(['notion'], array_column($rows, 'slug'));
        self::assertTrue($rows[0]['connected']);
        self::assertTrue($rows[0]['configured']);
        self::assertTrue($rows[0]['writes']);

        $suggestions = $service->suggestions($this->user(), $this->workspace(), 2);
        self::assertSame(['gmail', 'slack'], array_column($suggestions['items'], 'slug'));
        self::assertTrue($suggestions['more']);
    }

    /**
     * @param array<string,array{0:int,1:array<string,mixed>}> $script
     * @param array<string,mixed> $toolkits
     */
    private function service(
        array $script,
        array $toolkits = ['gmail' => ['mode' => 'read', 'auth_config_id' => 'ac_gmail']],
        ?string $apiKey = null,
    ): ComposioConnectionService {
        $client = $this->client($script);

        return new ComposioConnectionService(
            new ComposioAccounts($client),
            $this->repository(),
            new ComposioToolkits($toolkits, $apiKey),
            new ComposioToolkitDirectory($client),
            $this->createMock(EntityManagerInterface::class),
        );
    }

    /** @param array<string,array{0:int,1:array<string,mixed>}> $script */
    private function client(array $script): ComposioClient
    {
        $transport = $this->createMock(ClientInterface::class);
        $transport->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request) use ($script): ResponseInterface {
                $call = $request->getMethod() . ' ' . $request->getUri()->getPath();
                $this->calls[] = $call;

                [$status, $body] = $script[$call] ?? [404, []];
                $response = new Response('php://memory', $status);
                $response->getBody()->write((string) json_encode($body));
                $response->getBody()->rewind();

                return $response;
            }
        );

        return new ComposioClient(
            $transport,
            new RequestFactory(),
            new StreamFactory(),
            'secret-key',
        );
    }

    private function repository(): ComposioConnectionRepositoryInterface
    {
        $repository = $this->createMock(ComposioConnectionRepositoryInterface::class);

        $repository->method('add')->willReturnCallback(
            function (ComposioConnectionEntity $connection): void {
                $this->stored[] = $connection;
            }
        );
        $repository->method('remove')->willReturnCallback(
            function (ComposioConnectionEntity $connection): void {
                $this->stored = array_values(array_filter(
                    $this->stored,
                    static fn (ComposioConnectionEntity $kept): bool => $kept !== $connection,
                ));
            }
        );
        $repository->method('findForUserAndToolkit')->willReturnCallback(
            function (Id $workspaceId, Id $userId, string $toolkit): ?ComposioConnectionEntity {
                foreach ($this->stored as $connection) {
                    if ($connection->getToolkit() === $toolkit) {
                        return $connection;
                    }
                }

                return null;
            }
        );
        $repository->method('listForUser')->willReturnCallback(
            fn (): array => $this->stored
        );

        return $repository;
    }

    private function user(): UserEntity
    {
        return $this->user ??= $this->mockUser();
    }

    private function workspace(): WorkspaceEntity
    {
        return $this->workspace ??= $this->mockWorkspace();
    }

    private function mockUser(): UserEntity
    {
        $user = $this->createMock(UserEntity::class);
        $user->method('getId')->willReturn(new Id('018f2c11-0000-7000-8000-000000000000'));

        return $user;
    }

    private function mockWorkspace(bool $granted = true): WorkspaceEntity
    {
        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->method('getId')->willReturn(new Id('018f2c11-1111-7000-8000-000000000000'));
        $workspace->method('hasUser')->willReturn(true);
        $workspace->method('getSubscription')->willReturn(
            $this->mockSubscription($granted)
        );

        return $workspace;
    }

    private function mockSubscription(bool $granted): SubscriptionEntity
    {
        $plan = $this->createMock(PlanSnapshotEntity::class);
        $plan->method('getConfig')->willReturn(new PlanConfig([
            'tools' => ['composio' => $granted, 'composio_write' => $granted],
        ]));

        $subscription = $this->createMock(SubscriptionEntity::class);
        $subscription->method('getPlan')->willReturn($plan);

        return $subscription;
    }
}
