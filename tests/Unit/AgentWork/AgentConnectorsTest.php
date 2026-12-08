<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\AgentConnectors;
use Billing\Domain\Entities\PlanSnapshotEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\PlanConfig;
use Composio\Application\ComposioActionKind;
use Composio\Application\ComposioToolkits;
use Composio\Domain\Entities\ComposioConnectionEntity;
use Composio\Domain\Repositories\ComposioConnectionRepositoryInterface;
use Composio\Infrastructure\Http\ComposioCatalog;
use Composio\Infrastructure\Http\ComposioClient;
use Composio\Infrastructure\Http\ComposioToolkitDirectory;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** Les connecteurs d'une routine : ce que l'admin permet, que la personne a connecté, avec les verrous d'écriture du chat. */
final class AgentConnectorsTest extends TestCase
{
    private const ACTIONS = [
        ['slug' => 'GMAIL_SEND_EMAIL', 'description' => 'Send an e-mail.'],
        ['slug' => 'GMAIL_FETCH_EMAILS', 'description' => 'Fetch e-mails.'],
    ];

    private array $actions = self::ACTIONS;

    /** 08/12: past the 20 offered by name, the rest of an application's actions is found by search, a change always approved. */
    public function testAnApplicationWithMoreActionsThanOfferedIsReachableBySearch(): void
    {
        $this->actions = [...self::ACTIONS, ...array_map(static fn (int $i): array => ['slug' => 'GMAIL_LIST_THING_' . $i, 'description' => 'List things.'], range(1, 20)),
            ['slug' => 'GMAIL_DELETE_MESSAGE', 'description' => 'Delete a message.']];
        $connection = $this->connection('gmail');
        $connectors = $this->connectors(['gmail' => ['mode' => 'write']], $connection);

        $run = $connectors->forRun($this->workspace(['composio' => true, 'composio_write' => true]), $this->user(), ['gmail'], ['gmail']);
        self::assertArrayNotHasKey('composio__gmail_delete_message', $run['tools'], 'beyond the cap');
        self::assertSame(['handler' => 'app_find', 'read_only' => true], array_intersect_key($run['tools'][AgentConnectors::FIND], ['handler' => 1, 'read_only' => 1]));
        self::assertTrue($run['tools'][AgentConnectors::ACT]['asks']);
        self::assertTrue($run['tools'][AgentConnectors::READ]['read_only']);
        self::assertSame(['connection_id' => (string) $connection->getId()], $run['connections'][AgentConnectors::APP . 'gmail']);

        // Without writing, nothing to act with.
        $reads = $connectors->forRun($this->workspace(['composio' => true]), $this->user(), ['gmail'], ['gmail']);
        self::assertArrayHasKey(AgentConnectors::READ, $reads['tools']);
        self::assertArrayNotHasKey(AgentConnectors::ACT, $reads['tools']);

        // A small application keeps its actions by name only, unless the sheet ticked some: they are a starting point.
        $this->actions = self::ACTIONS;
        $small = $this->connectors(['gmail' => ['mode' => 'write']], $connection);
        $workspace = $this->workspace(['composio' => true, 'composio_write' => true]);
        self::assertArrayNotHasKey(AgentConnectors::FIND, $small->forRun($workspace, $this->user(), ['gmail'], ['gmail'])['tools']);
        $ticked = $small->forRun($workspace, $this->user(), ['gmail'], ['gmail'], true, ['gmail' => ['GMAIL_FETCH_EMAILS']]);
        self::assertSame(['composio__gmail_fetch_emails', AgentConnectors::FIND, AgentConnectors::READ, AgentConnectors::ACT], array_keys($ticked['tools']));
    }

    public function testAnActionFoundBySearchIsNamedForTheApproval(): void
    {
        $operation = ['payload' => ['name' => AgentConnectors::ACT, 'arguments' => ['app' => 'outlook', 'action' => 'OUTLOOK_DELETE_MESSAGE', 'arguments' => []]]];

        self::assertSame('Outlook · Delete message', \AgentWork\Application\MissionTools::operationLabel($operation));
        self::assertSame('Chercher une action dans un logiciel', \AgentWork\Application\MissionTools::operationLabel(['payload' => ['name' => AgentConnectors::FIND, 'arguments' => []]]));
    }

    public function testTheSearchRanksTheActionsByTheirName(): void
    {
        $actions = [
            ['slug' => 'OUTLOOK_LIST_MESSAGES', 'description' => 'List messages, to delete later.', 'parameters' => [], 'read_only' => true],
            ['slug' => 'OUTLOOK_DELETE_MESSAGE', 'description' => 'Moves a message to Deleted Items.', 'parameters' => ['type' => 'object'], 'read_only' => false],
            ['slug' => 'OUTLOOK_CREATE_DRAFT', 'description' => 'Create a draft.', 'parameters' => [], 'read_only' => false],
        ];

        $found = AgentConnectors::search($actions, 'delete message');
        self::assertSame(['OUTLOOK_DELETE_MESSAGE', 'OUTLOOK_LIST_MESSAGES'], array_column($found, 'action'));
        self::assertFalse($found[0]['read_only']);
        self::assertSame(['type' => 'object'], $found[0]['parameters']);
        self::assertSame([], AgentConnectors::search($actions, 'xyzzy'));
    }

    public function testARunGetsOnlyTheAllowedConnectedToolsBoundToThePersonsConnection(): void
    {
        $connection = $this->connection('gmail');
        $connectors = $this->connectors(['gmail' => ['mode' => 'write'], 'slack' => ['mode' => 'read']], $connection);

        $run = $connectors->forRun($this->workspace(['composio' => true, 'composio_write' => true]), $this->user(), ['gmail'], ['gmail', 'slack']);

        // Slack is chosen but not allowed to this Agent: it is not offered.
        self::assertSame(['composio__gmail_fetch_emails', 'composio__gmail_send_email'], array_keys($run['tools']));
        self::assertSame('composio', $run['tools']['composio__gmail_send_email']['handler']);
        self::assertFalse($run['tools']['composio__gmail_send_email']['read_only']);
        self::assertSame(['connection_id' => (string) $connection->getId()], $run['connections']['composio__gmail_fetch_emails']);
    }

    /** 14/11: the sheet ticks a toolkit's actions; the run gets only those, and a toolkit left out keeps them all. */
    public function testARunGetsOnlyTheActionsTheSheetTicked(): void
    {
        $connectors = $this->connectors(['gmail' => ['mode' => 'write']], $this->connection('gmail'));
        $workspace = $this->workspace(['composio' => true, 'composio_write' => true]);

        $ticked = $connectors->forRun($workspace, $this->user(), ['gmail'], ['gmail'], true, ['gmail' => ['GMAIL_FETCH_EMAILS']]);
        // 08/12, Yves: the ticks are a starting point; the rest is found by search.
        self::assertSame(['composio__gmail_fetch_emails', AgentConnectors::FIND, AgentConnectors::READ, AgentConnectors::ACT], array_keys($ticked['tools']));
        $other = $connectors->forRun($workspace, $this->user(), ['gmail'], ['gmail'], true, ['slack' => []]);
        self::assertCount(2, $other['tools']);
        // The sheet lists them in a run's order, reads told apart.
        self::assertSame([['slug' => 'GMAIL_FETCH_EMAILS', 'read_only' => true, 'description' => 'Fetch e-mails.'],
            ['slug' => 'GMAIL_SEND_EMAIL', 'read_only' => false, 'description' => 'Send an e-mail.']], $connectors->actionsOf('gmail'));
    }

    /** 27/10: a read the person set to « Requires approval » is offered, marked to wait for them. */
    public function testAReadThePersonWantsToApproveIsMarkedToAsk(): void
    {
        $connection = $this->connection('gmail');
        $connection->setPermission('GMAIL_FETCH_EMAILS', ComposioConnectionEntity::ASK, true);
        $run = $this->connectors(['gmail' => ['mode' => 'read']], $connection)
            ->forRun($this->workspace(['composio' => true]), $this->user(), ['gmail'], ['gmail'], false);

        self::assertTrue($run['tools']['composio__gmail_fetch_emails']['asks']);
        self::assertTrue($run['tools']['composio__gmail_fetch_emails']['read_only']);
    }

    public function testWritingStaysClosedWithoutThePlanOrTheToolkitAllowingIt(): void
    {
        $readOnlyPlan = $this->connectors(['gmail' => ['mode' => 'write']], $this->connection('gmail'))
            ->forRun($this->workspace(['composio' => true, 'composio_write' => false]), $this->user(), ['gmail'], ['gmail']);
        $readOnlyToolkit = $this->connectors(['gmail' => ['mode' => 'read']], $this->connection('gmail'))
            ->forRun($this->workspace(['composio' => true, 'composio_write' => true]), $this->user(), ['gmail'], ['gmail']);

        self::assertSame(['composio__gmail_fetch_emails'], array_keys($readOnlyPlan['tools']));
        self::assertSame(['composio__gmail_fetch_emails'], array_keys($readOnlyToolkit['tools']));

        // A run that may not write (the admin's automated test) only reads, even where writing is open (recette t07, 30/09).
        $readOnly = $this->connectors(['gmail' => ['mode' => 'write']], $this->connection('gmail'))
            ->forRun($this->workspace(['composio' => true, 'composio_write' => true]), $this->user(), ['gmail'], ['gmail'], false);
        self::assertSame(['composio__gmail_fetch_emails'], array_keys($readOnly['tools']));
    }

    /** Verrou 1 (07/12): alone, an Agent writes to a connected app, but every write waits for a person's approval. */
    public function testARunNobodyWatchesWritesOnlyWithAnApprovalWhateverThePersonChose(): void
    {
        $connection = $this->connection('gmail');
        $connection->setPermission('GMAIL_SEND_EMAIL', ComposioConnectionEntity::ALWAYS, false);
        $run = $this->connectors(['gmail' => ['mode' => 'write']], $connection)
            ->forRun($this->workspace(['composio' => true, 'composio_write' => true]), $this->user(), ['gmail'], ['gmail'], true, [], true);

        self::assertSame(['composio__gmail_send_email', 'composio__gmail_fetch_emails'], array_keys($run['tools']));
        self::assertTrue($run['tools']['composio__gmail_send_email']['asks'], 'a write waits, even set to « always » for the chat');
        self::assertFalse($run['tools']['composio__gmail_fetch_emails']['asks'], 'a read goes through as before');

        // The plan still closes writing for everyone.
        $closed = $this->connectors(['gmail' => ['mode' => 'write']], $connection)
            ->forRun($this->workspace(['composio' => true, 'composio_write' => false]), $this->user(), ['gmail'], ['gmail'], true, [], true);
        self::assertSame(['composio__gmail_fetch_emails'], array_keys($closed['tools']));
    }

    public function testNothingIsOfferedWithoutComposioInThePlanOrAConnection(): void
    {
        $noPlan = $this->connectors(['gmail' => ['mode' => 'write']], $this->connection('gmail'))
            ->forRun($this->workspace(['composio' => false]), $this->user(), ['gmail'], ['gmail']);
        $notConnected = $this->connectors(['gmail' => ['mode' => 'write']], null)
            ->forRun($this->workspace(['composio' => true, 'composio_write' => true]), $this->user(), ['gmail'], ['gmail']);

        self::assertSame(['tools' => [], 'connections' => []], $noPlan);
        self::assertSame(['tools' => [], 'connections' => []], $notConnected);
    }

    /** t07 (06/10): an unplugged Gmail is named before the run, so the routine waits instead of answering « not done ». */
    public function testARoutineKnowsWhichOfItsConnectorsWouldNotReachTheRun(): void
    {
        $plan = $this->workspace(['composio' => true]);

        self::assertSame([], $this->connectors(['gmail' => ['mode' => 'read']], $this->connection('gmail'))->missing($plan, $this->user(), ['gmail']));
        self::assertSame(['Gmail'], $this->connectors(['gmail' => ['mode' => 'read']], null)->missing($plan, $this->user(), ['gmail']));
        self::assertSame(['Gmail'], $this->connectors(['gmail' => ['mode' => 'read']], $this->connection('gmail'))->missing($this->workspace(['composio' => false]), $this->user(), ['gmail']));
        self::assertSame([], $this->connectors(['gmail' => ['mode' => 'read']], null)->missing($plan, $this->user(), []));
    }

    public function testTheFormSeesWhatIsOpenAndWhatThePersonConnected(): void
    {
        $connectors = $this->connectors(['gmail' => ['mode' => 'write'], 'slack' => ['mode' => 'read']], $this->connection('gmail'));

        self::assertSame([
            ['toolkit' => 'gmail', 'label' => 'Gmail', 'logo' => null, 'connected' => true],
            ['toolkit' => 'slack', 'label' => 'Slack', 'logo' => null, 'connected' => false],
        ], $connectors->offered($this->workspace(['composio' => true]), $this->user()));
        // A routine only reads with its connectors, whatever the plan opens (r03): the form announces no writing.
        self::assertSame([], array_column($connectors->offered($this->workspace(['composio' => true, 'composio_write' => true]), $this->user()), 'writes'));
        self::assertSame([], $connectors->offered($this->workspace(['composio' => false]), $this->user()));
    }

    public function testOpenAllModeOffersConnectedAndCatalogueConnectorsExcludingDisabled(): void
    {
        $transport = $this->createMock(ClientInterface::class);
        $transport->method('sendRequest')->willReturnCallback(function (\Psr\Http\Message\RequestInterface $request) {
            $path = $request->getUri()->getPath();
            $body = match (true) {
                $path === '/api/v3.1/toolkits/notion' => ['name' => 'Notion', 'meta' => ['logo' => 'https://logos.composio.dev/api/notion']],
                $path === '/api/v3.1/toolkits' => ['items' => [
                    ['slug' => 'notion', 'name' => 'Notion', 'no_auth' => false, 'meta' => ['logo' => 'https://logos.composio.dev/api/notion']],
                    ['slug' => 'blocked', 'name' => 'Blocked', 'no_auth' => false, 'meta' => []],
                    ['slug' => 'public_only', 'name' => 'Public', 'no_auth' => true, 'meta' => []],
                    ['slug' => 'slack', 'name' => 'Slack', 'no_auth' => false, 'meta' => ['logo' => 'https://logos.composio.dev/api/slack']],
                ]],
                default => ['items' => []],
            };
            $response = new Response('php://memory', 200);
            $response->getBody()->write((string) json_encode($body));
            $response->getBody()->rewind();
            return $response;
        });
        $client = new ComposioClient($transport, new RequestFactory(), new StreamFactory(), 'ak_live');
        $connection = $this->connection('notion');
        $repository = $this->createMock(ComposioConnectionRepositoryInterface::class);
        $repository->method('listForUser')->willReturn([$connection]);

        $connectors = new AgentConnectors(
            new ComposioCatalog($client),
            $repository,
            new ComposioToolkits(['blocked' => ['mode' => 'off']], 'ak_live'),
            new ComposioActionKind(),
            new ComposioToolkitDirectory($client),
        );

        self::assertSame([
            ['toolkit' => 'notion', 'label' => 'Notion', 'logo' => 'https://logos.composio.dev/api/notion', 'connected' => true],
            ['toolkit' => 'slack', 'label' => 'Slack', 'logo' => 'https://logos.composio.dev/api/slack', 'connected' => false],
        ], $connectors->offered($this->workspace(['composio' => true]), $this->user()));
    }

    private function connectors(array $toolkits, ?ComposioConnectionEntity $connection): AgentConnectors
    {
        $repository = $this->createMock(ComposioConnectionRepositoryInterface::class);
        $repository->method('findForUserAndToolkit')->willReturnCallback(fn ($ws, $user, string $toolkit) => $connection?->getToolkit() === $toolkit ? $connection : null);
        $repository->method('listForUser')->willReturn($connection ? [$connection] : []);

        return new AgentConnectors(new ComposioCatalog($this->client()), $repository, new ComposioToolkits($toolkits), new ComposioActionKind());
    }

    private function client(): ComposioClient
    {
        $payload = ['items' => array_map(static fn (array $action): array => $action + ['input_parameters' => ['type' => 'object', 'properties' => []]], $this->actions)];
        $transport = $this->createMock(ClientInterface::class);
        $transport->method('sendRequest')->willReturnCallback(function () use ($payload) {
            $response = new Response('php://memory', 200);
            $response->getBody()->write((string) json_encode($payload));
            $response->getBody()->rewind();
            return $response;
        });

        return new ComposioClient($transport, new RequestFactory(), new StreamFactory(), 'secret-key');
    }

    private function connection(string $toolkit): ComposioConnectionEntity
    {
        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->method('hasUser')->willReturn(true);
        $connection = new ComposioConnectionEntity($workspace, $this->createMock(UserEntity::class), $toolkit);
        $connection->activate('ca_' . $toolkit);

        return $connection;
    }

    /** @param array<string,bool> $tools */
    private function workspace(array $tools): WorkspaceEntity
    {
        $plan = $this->createMock(PlanSnapshotEntity::class);
        $plan->method('getConfig')->willReturn(new PlanConfig(['tools' => $tools]));
        $subscription = $this->createMock(SubscriptionEntity::class);
        $subscription->method('getPlan')->willReturn($plan);
        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->method('getSubscription')->willReturn($subscription);
        $workspace->method('getId')->willReturn(new Id('018f2c11-1111-7000-8000-000000000000'));

        return $workspace;
    }

    private function user(): UserEntity
    {
        $user = $this->createMock(UserEntity::class);
        $user->method('getId')->willReturn(new Id('018f2c11-0000-7000-8000-000000000000'));

        return $user;
    }
}
