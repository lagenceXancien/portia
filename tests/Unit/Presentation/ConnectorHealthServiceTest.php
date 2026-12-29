<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use AgentWork\Infrastructure\Persistence\AgentWorkSchema;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Composio\Application\ComposioTriggerService;
use Composio\Domain\Entities\ComposioConnectionEntity;
use Composio\Domain\Repositories\ComposioConnectionRepositoryInterface;
use Composio\Infrastructure\Http\ComposioAccounts;
use Composio\Infrastructure\Http\ComposioClient;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Http\Discovery\Psr17Factory;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Domain\ValueObjects\ConnectionState;
use Mcp\Domain\ValueObjects\SyncAttempts;
use PHPUnit\Framework\TestCase;
use Presentation\Services\ConnectorHealthService;
use Presentation\Services\OperationalAlerts;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Shared\Domain\ValueObjects\Id;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

final class ConnectorHealthServiceTest extends TestCase
{
    private MissionStore $store;
    private OperationalAlerts $alerts;
    private Psr17Factory $psr17;

    protected function setUp(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) {
            $db->executeStatement($sql);
        }
        $this->store = new MissionStore($db);
        $this->alerts = new OperationalAlerts($this->store);
        $this->psr17 = new Psr17Factory();
    }

    public function testMcpFailureThresholdDeduplicationAndAutoResolve(): void
    {
        $workspaceId = '11111111-1111-4111-8111-111111111111';
        $ownerId = '22222222-2222-4222-8222-222222222222';
        $memberId = '33333333-3333-4333-8333-333333333333';
        $connId = '44444444-4444-4444-8444-444444444444';

        $service = new ConnectorHealthService(
            $this->store,
            $this->alerts,
            null,
            null,
            null,
        );

        // 1. First transient sync failure while still READY (syncAttempts = 1) -> no alert yet.
        $conn1 = $this->mockMcpConnection($connId, $workspaceId, $ownerId, $memberId, 'HubSpot MCP', ConnectionState::READY, 1);
        $service->onMcpFailure($conn1, 'Temporary timeout');
        self::assertCount(0, $this->alerts->openForUser($workspaceId, $memberId));

        // 2. Second consecutive failure (syncAttempts = 2) -> raises 1 alert for member.
        $conn2 = $this->mockMcpConnection($connId, $workspaceId, $ownerId, $memberId, 'HubSpot MCP', ConnectionState::ERROR, 2);
        $service->onMcpFailure($conn2, 'Server unreachable');
        $open = $this->alerts->openForUser($workspaceId, $memberId);
        self::assertCount(1, $open);
        self::assertSame(OperationalAlerts::CONNECTOR_DISCONNECTED, $open[0]['type']);
        self::assertSame('/app/settings/connections/' . $connId, $open[0]['href']);
        self::assertStringContainsString('HubSpot MCP', $open[0]['title']);

        // 3. Repeated failure -> deduplicated (still exactly 1 open alert).
        $conn3 = $this->mockMcpConnection($connId, $workspaceId, $ownerId, $memberId, 'HubSpot MCP', ConnectionState::NEEDS_AUTH, 3);
        $service->onMcpFailure($conn3, 'Token expired');
        self::assertCount(1, $this->alerts->openForUser($workspaceId, $memberId));

        // 4. Healthy sync / OAuth reconnection -> auto-resolves cleanly!
        $service->onMcpHealthy($conn3);
        self::assertCount(0, $this->alerts->openForUser($workspaceId, $memberId));
    }

    /** The alert's button is written in the reader's language, like its title (11/12). */
    public function testMcpAlertButtonIsWrittenWithinTheReadersLocale(): void
    {
        $workspaceId = '11111111-1111-4111-8111-111111111111';
        $memberId = '33333333-3333-4333-8333-333333333333';
        $locales = $this->createMock(\Shared\Infrastructure\I18n\LocaleTranslator::class);
        $locales->method('within')->willReturnCallback(
            static function (?string $locale, callable $callback) {
                $out = $callback();
                return is_array($out) ? array_map(static fn (string $v): string => "[{$locale}] {$v}", $out) : $out;
            }
        );
        $service = new ConnectorHealthService($this->store, $this->alerts, null, null, null, $locales);

        $conn = $this->mockMcpConnection(
            '44444444-4444-4444-8444-444444444444',
            $workspaceId,
            '22222222-2222-4222-8222-222222222222',
            $memberId,
            'HubSpot MCP',
            ConnectionState::ERROR,
            2,
        );
        $service->onMcpFailure($conn, 'Server unreachable');

        $open = $this->alerts->openForUser($workspaceId, $memberId);
        self::assertCount(1, $open);
        self::assertSame('[fr-FR] Reconnect', $open[0]['action_label']);
        self::assertStringStartsWith('[fr-FR] ', $open[0]['title']);
    }

    public function testComposioExpiredProbeTargetsOwnerAndImpactedProcessesAndAutoResolves(): void
    {
        $workspaceId = '11111111-1111-4111-8111-111111111111';
        $ownerId = '22222222-2222-4222-8222-222222222222';
        $memberId = '33333333-3333-4333-8333-333333333333';
        $connId = '55555555-5555-4555-8555-555555555555';

        // Seed a published process + an active Composio trigger bound to this user's Gmail connection.
        $proc = $this->store->create('process', $workspaceId, $ownerId, 'process:p1', ['name' => 'Nouveau prospect'], null, 'published');
        $this->store->create(
            ComposioTriggerService::KIND,
            $workspaceId,
            $memberId,
            'composio-trigger:' . $proc['id'],
            [
                'process_id' => $proc['id'],
                'toolkit' => 'gmail',
                'connected_account_id' => 'ca_gmail_expired',
                'trigger_slug' => 'GMAIL_NEW_GMAIL_MESSAGE',
            ],
            $proc['id'],
            'active',
        );

        // Mock Composio API returning EXPIRED for ca_gmail_expired.
        $http = new class ($this->psr17) implements ClientInterface {
            public function __construct(private Psr17Factory $psr17) {}
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return $this->psr17->createResponse(200)
                    ->withHeader('Content-Type', 'application/json')
                    ->withBody($this->psr17->createStream((string) json_encode(['id' => 'ca_gmail_expired', 'status' => 'EXPIRED'])));
            }
        };
        $client = new ComposioClient($http, $this->psr17, $this->psr17, 'ak_test', 'test', null);
        $accounts = new ComposioAccounts($client);

        $owner = $this->createMock(UserEntity::class);
        $owner->method('getId')->willReturn(new Id($ownerId));
        $member = $this->createMock(UserEntity::class);
        $member->method('getId')->willReturn(new Id($memberId));
        $ws = $this->createMock(WorkspaceEntity::class);
        $ws->method('getId')->willReturn(new Id($workspaceId));
        $ws->method('getOwner')->willReturn($owner);

        $conn = $this->createMock(ComposioConnectionEntity::class);
        $conn->method('getId')->willReturn(new Id($connId));
        $conn->method('getWorkspace')->willReturn($ws);
        $conn->method('getUser')->willReturn($member);
        $conn->method('getToolkit')->willReturn('gmail');
        $conn->method('getConnectedAccountId')->willReturn('ca_gmail_expired');
        $conn->method('isUsable')->willReturn(true);
        $conn->expects(self::once())->method('fail');

        $repo = $this->createMock(ComposioConnectionRepositoryInterface::class);
        $repo->method('listActive')->willReturn([$conn]);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');

        $service = new ConnectorHealthService($this->store, $this->alerts, $accounts, $repo, $em);
        $stats = $service->probeComposioBatch(15, 35.0);

        self::assertSame(1, $stats['checked']);
        self::assertSame(1, $stats['failed']);

        // Both the connection holder (member) AND the workspace owner (since an active process uses it) receive the alert!
        $memberAlerts = $this->alerts->openForUser($workspaceId, $memberId);
        $ownerAlerts = $this->alerts->openForUser($workspaceId, $ownerId);
        self::assertCount(1, $memberAlerts);
        self::assertCount(1, $ownerAlerts);
        self::assertSame('/app/settings/connections', $memberAlerts[0]['href']);
        self::assertContains('Nouveau prospect', $memberAlerts[0]['meta']['impacted_processes'] ?? []);

        // Auto-resolve when user reconnects Gmail.
        $service->onComposioHealthy($workspaceId, $connId);
        self::assertCount(0, $this->alerts->openForUser($workspaceId, $memberId));
        self::assertCount(0, $this->alerts->openForUser($workspaceId, $ownerId));
    }

    /** 29/12: an account removed at Composio stayed « Connected » until the next round. */
    public function testAnAccountAnActionWasRefusedByIsLookedAtAtOnce(): void
    {
        [$member] = Fixtures::userAndWorkspace();
        $ws = $member->createWorkspace(new Name('Essai'));
        [$workspaceId, $memberId] = [(string) $ws->getId(), (string) $member->getId()];
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::once())->method('sendRequest')->willReturn($this->psr17->createResponse(404)->withBody(
            $this->psr17->createStream('{"error":{"message":"gone","slug":"ConnectedAccount_ResourceNotFound"}}'),
        ));
        $accounts = new ComposioAccounts(new ComposioClient($http, $this->psr17, $this->psr17, 'ak_test', 'test', null));
        $gone = new ComposioConnectionEntity($ws, $member, 'gmail');
        $gone->activate('ca_gone');
        $other = new ComposioConnectionEntity($ws, $member, 'outlook');
        $other->activate('ca_other');
        $repo = $this->createMock(ComposioConnectionRepositoryInterface::class);
        $repo->method('listForSubject')->willReturn([$gone, $other]);

        (new ConnectorHealthService($this->store, $this->alerts, $accounts, $repo, null))
            ->probeComposioAccount($memberId, 'ca_gone');

        self::assertFalse($gone->isUsable());
        self::assertTrue($other->isUsable());
        self::assertCount(1, $this->alerts->openForUser($workspaceId, $memberId));
    }

    public function testComposioTransientNetworkErrorBacksOffWithoutFalsePositiveAlert(): void
    {
        $workspaceId = '11111111-1111-4111-8111-111111111111';
        $memberId = '33333333-3333-4333-8333-333333333333';
        $connId = '66666666-6666-4666-8666-666666666666';

        $http = new class ($this->psr17) implements ClientInterface {
            public function __construct(private Psr17Factory $psr17) {}
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return $this->psr17->createResponse(502)->withBody($this->psr17->createStream('Bad Gateway'));
            }
        };
        $client = new ComposioClient($http, $this->psr17, $this->psr17, 'ak_test', 'test', null);
        $accounts = new ComposioAccounts($client);

        $member = $this->createMock(UserEntity::class);
        $member->method('getId')->willReturn(new Id($memberId));
        $ws = $this->createMock(WorkspaceEntity::class);
        $ws->method('getId')->willReturn(new Id($workspaceId));
        $ws->method('getOwner')->willReturn($member);

        $conn = $this->createMock(ComposioConnectionEntity::class);
        $conn->method('getId')->willReturn(new Id($connId));
        $conn->method('getWorkspace')->willReturn($ws);
        $conn->method('getUser')->willReturn($member);
        $conn->method('getToolkit')->willReturn('slack');
        $conn->method('getConnectedAccountId')->willReturn('ca_slack_1');
        $conn->method('isUsable')->willReturn(true);
        $conn->expects(self::never())->method('fail');

        $repo = $this->createMock(ComposioConnectionRepositoryInterface::class);
        $repo->method('listActive')->willReturn([$conn]);
        $em = $this->createMock(EntityManagerInterface::class);

        $service = new ConnectorHealthService($this->store, $this->alerts, $accounts, $repo, $em);
        $first = $service->probeComposioBatch(15, 35.0);
        self::assertSame(1, $first['checked']);
        self::assertSame(0, $first['failed']);
        self::assertCount(0, $this->alerts->openForUser($workspaceId, $memberId));

        // Second immediate probe is skipped due to backoff.
        $second = $service->probeComposioBatch(15, 35.0);
        self::assertSame(0, $second['checked']);
        self::assertSame(1, $second['skipped']);
    }

    public function testComposioProbePaginatesPastFreshFirstPage(): void
    {
        $workspaceId = '11111111-1111-4111-8111-111111111111';
        $userId = '33333333-3333-4333-8333-333333333333';

        // Mark 100 page-1 connections as freshly checked so page 1 is entirely skipped.
        $page1 = [];
        for ($i = 0; $i < 100; $i++) {
            $cid = sprintf('00000000-0000-4000-8000-%012d', $i + 1);
            $this->store->create(
                ConnectorHealthService::PROBE_KIND,
                $workspaceId,
                $userId,
                'composio:' . $cid,
                ['next_check_at' => time() + 3600],
                $cid,
                'healthy',
            );
            $page1[] = $this->mockComposioConnection($cid, $workspaceId, $userId, $userId, 'gmail', 'ca_fresh_' . $i);
        }

        // Page 2 has 1 due connection that is EXPIRED.
        $dueConnId = '77777777-7777-4777-8777-777777777777';
        $dueConn = $this->mockComposioConnection($dueConnId, $workspaceId, $userId, $userId, 'hubspot', 'ca_page2_expired');
        $dueConn->expects(self::once())->method('fail');

        $http = new class ($this->psr17) implements ClientInterface {
            public function __construct(private Psr17Factory $psr17) {}
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return $this->psr17->createResponse(200)
                    ->withHeader('Content-Type', 'application/json')
                    ->withBody($this->psr17->createStream((string) json_encode(['id' => 'ca_page2_expired', 'status' => 'EXPIRED'])));
            }
        };
        $accounts = new ComposioAccounts(new ComposioClient($http, $this->psr17, $this->psr17, 'ak_test', 'test', null));

        $repo = $this->createMock(ComposioConnectionRepositoryInterface::class);
        $repo->method('listActive')->willReturnCallback(
            static fn (int $limit, int $offset = 0): array => $offset === 0 ? $page1 : ($offset === 100 ? [$dueConn] : []),
        );

        $service = new ConnectorHealthService($this->store, $this->alerts, $accounts, $repo, $this->createMock(EntityManagerInterface::class));
        $stats = $service->probeComposioBatch(15, 35.0);

        self::assertSame(100, $stats['skipped']);
        self::assertSame(1, $stats['checked']);
        self::assertSame(1, $stats['failed']);
        self::assertCount(1, $this->alerts->openForUser($workspaceId, $userId));
    }

    public function testComposioExpiredDoesNotBlameColleagueProcessOnSameToolkit(): void
    {
        $workspaceId = '11111111-1111-4111-8111-111111111111';
        $ownerId = '22222222-2222-4222-8222-222222222222';
        $bobId = '33333333-3333-4333-8333-333333333333';
        $bobConnId = '88888888-8888-4888-8888-888888888888';

        // Alice's process uses Alice's Gmail account (ca_alice_gmail).
        $proc = $this->store->create('process', $workspaceId, $ownerId, 'process:alice', ['name' => 'Processus Alice'], null, 'published');
        $this->store->create(
            ComposioTriggerService::KIND,
            $workspaceId,
            $ownerId,
            'composio-trigger:' . $proc['id'],
            ['process_id' => $proc['id'], 'toolkit' => 'gmail', 'connected_account_id' => 'ca_alice_gmail'],
            $proc['id'],
            'active',
        );

        // Bob's Gmail account (ca_bob_gmail) expires.
        $bobConn = $this->mockComposioConnection($bobConnId, $workspaceId, $ownerId, $bobId, 'gmail', 'ca_bob_gmail');
        $bobConn->expects(self::once())->method('fail');

        $http = new class ($this->psr17) implements ClientInterface {
            public function __construct(private Psr17Factory $psr17) {}
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return $this->psr17->createResponse(200)
                    ->withHeader('Content-Type', 'application/json')
                    ->withBody($this->psr17->createStream((string) json_encode(['id' => 'ca_bob_gmail', 'status' => 'EXPIRED'])));
            }
        };
        $accounts = new ComposioAccounts(new ComposioClient($http, $this->psr17, $this->psr17, 'ak_test', 'test', null));
        $repo = $this->createMock(ComposioConnectionRepositoryInterface::class);
        $repo->method('listActive')->willReturn([$bobConn]);

        $service = new ConnectorHealthService($this->store, $this->alerts, $accounts, $repo, $this->createMock(EntityManagerInterface::class));
        $service->probeComposioBatch(15, 35.0);

        // Bob gets the alert with NO impacted processes, and the workspace owner is NOT falsely alerted.
        $bobAlerts = $this->alerts->openForUser($workspaceId, $bobId);
        self::assertCount(1, $bobAlerts);
        self::assertSame([], $bobAlerts[0]['meta']['impacted_processes'] ?? []);
        self::assertCount(0, $this->alerts->openForUser($workspaceId, $ownerId));
    }

    private function mockComposioConnection(
        string $connId,
        string $workspaceId,
        string $ownerId,
        string $holderId,
        string $toolkit,
        string $accountId,
    ): ComposioConnectionEntity {
        $owner = $this->createMock(UserEntity::class);
        $owner->method('getId')->willReturn(new Id($ownerId));
        $holder = $this->createMock(UserEntity::class);
        $holder->method('getId')->willReturn(new Id($holderId));
        $ws = $this->createMock(WorkspaceEntity::class);
        $ws->method('getId')->willReturn(new Id($workspaceId));
        $ws->method('getOwner')->willReturn($owner);

        $conn = $this->createMock(ComposioConnectionEntity::class);
        $conn->method('getId')->willReturn(new Id($connId));
        $conn->method('getWorkspace')->willReturn($ws);
        $conn->method('getUser')->willReturn($holder);
        $conn->method('getToolkit')->willReturn($toolkit);
        $conn->method('getConnectedAccountId')->willReturn($accountId);
        $conn->method('isUsable')->willReturn(true);

        return $conn;
    }

    private function mockMcpConnection(
        string $connId,
        string $workspaceId,
        string $ownerId,
        string $memberId,
        string $connectorName,
        ConnectionState $state,
        int $attempts,
    ): ConnectionEntity {
        $owner = $this->createMock(UserEntity::class);
        $owner->method('getId')->willReturn(new Id($ownerId));
        $member = $this->createMock(UserEntity::class);
        $member->method('getId')->willReturn(new Id($memberId));
        $ws = $this->createMock(WorkspaceEntity::class);
        $ws->method('getId')->willReturn(new Id($workspaceId));
        $ws->method('getOwner')->willReturn($owner);

        $connector = $this->createMock(ConnectorEntity::class);
        $connector->method('getName')->willReturn(new \Mcp\Domain\ValueObjects\Name($connectorName));

        $conn = $this->createMock(ConnectionEntity::class);
        $conn->method('getId')->willReturn(new Id($connId));
        $conn->method('getWorkspace')->willReturn($ws);
        $conn->method('getUser')->willReturn($member);
        $conn->method('getConnector')->willReturn($connector);
        $conn->method('getState')->willReturn($state);
        $conn->method('isUsable')->willReturn($state === ConnectionState::READY);
        $conn->method('getSyncAttempts')->willReturn(new SyncAttempts($attempts));

        return $conn;
    }
}
