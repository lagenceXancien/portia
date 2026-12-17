<?php

declare(strict_types=1);

namespace Tests\Unit\Composio;

use AgentWork\Infrastructure\Persistence\AgentWorkSchema;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Composio\Application\ComposioConnectionService;
use Composio\Application\ComposioTriggerService;
use Composio\Domain\Entities\ComposioConnectionEntity;
use Composio\Domain\Repositories\ComposioConnectionRepositoryInterface;
use Composio\Infrastructure\Http\ComposioClient;
use Composio\Infrastructure\Http\ComposioTriggers;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Easy\Http\Message\RequestMethod;
use Http\Discovery\Psr17Factory;
use Option\Application\OptionSecretPolicy;
use PHPUnit\Framework\TestCase;
use Presentation\Services\OperationalAlerts;
use Presentation\Services\ProcessRuns;
use Presentation\Services\ProcessTemplates;
use Presentation\Services\ProcessWebhookService;
use Presentation\Services\WebhookAnswerMapper;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

final class ComposioTriggerServiceTest extends TestCase
{
    private MissionStore $store;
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
        $this->psr17 = new Psr17Factory();
    }

    public function testComposioTriggersHttpClientListsUpsertsTogglesAndDeletes(): void
    {
        $recorded = [];
        $http = new class ($this->psr17, $recorded) implements ClientInterface {
            /** @param list<array{method:string,uri:string,body:string}> $recorded */
            public function __construct(private Psr17Factory $psr17, public array &$recorded) {}
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $body = (string) $request->getBody();
                $this->recorded[] = [
                    'method' => $request->getMethod(),
                    'uri' => (string) $request->getUri(),
                    'body' => $body,
                ];
                $path = $request->getUri()->getPath();
                if ($request->getMethod() === 'GET' && str_contains($path, '/api/v3/triggers_types')) {
                    $json = json_encode([
                        'items' => [[
                            'slug' => 'GMAIL_NEW_GMAIL_MESSAGE',
                            'name' => 'New Gmail message',
                            'description' => 'Fires when a new email arrives.',
                            'toolkit' => ['slug' => 'gmail'],
                            'config' => ['type' => 'object', 'properties' => ['labelIds' => ['type' => 'string', 'title' => 'Label']]],
                        ]],
                    ]);
                } elseif ($request->getMethod() === 'POST' && str_contains($path, '/upsert')) {
                    $json = json_encode(['trigger_id' => 'trig_abc_123']);
                } else {
                    $json = json_encode(['status' => 'ok']);
                }
                return $this->psr17->createResponse(200)
                    ->withHeader('Content-Type', 'application/json')
                    ->withBody($this->psr17->createStream((string) $json));
            }
        };

        $client = new ComposioClient($http, $this->psr17, $this->psr17, 'ak_test_key', 'test', null);
        $triggers = new ComposioTriggers($client);

        $types = $triggers->listTypes(['gmail']);
        self::assertCount(1, $types);
        self::assertSame('GMAIL_NEW_GMAIL_MESSAGE', $types[0]['slug']);
        self::assertSame('gmail', $types[0]['toolkit']);

        $upserted = $triggers->upsertInstance('GMAIL_NEW_GMAIL_MESSAGE', 'ca_123', ['labelIds' => 'INBOX']);
        self::assertSame('trig_abc_123', $upserted['trigger_id']);

        $triggers->setEnabled('trig_abc_123', false);
        $triggers->deleteInstance('trig_abc_123');

        self::assertCount(4, $recorded);
        self::assertSame('GET', $recorded[0]['method']);
        self::assertStringContainsString('/api/v3/triggers_types', $recorded[0]['uri']);
        self::assertSame('POST', $recorded[1]['method']);
        self::assertStringContainsString('/api/v3.1/trigger_instances/GMAIL_NEW_GMAIL_MESSAGE/upsert', $recorded[1]['uri']);
        self::assertSame('PATCH', $recorded[2]['method']);
        self::assertStringContainsString('/api/v3/trigger_instances/manage/trig_abc_123', $recorded[2]['uri']);
        self::assertSame('DELETE', $recorded[3]['method']);
        self::assertStringContainsString('/api/v3/trigger_instances/manage/trig_abc_123', $recorded[3]['uri']);
    }

    public function testDeletingATriggerComposioNoLongerKnowsIsQuiet(): void
    {
        $http = new class ($this->psr17) implements ClientInterface {
            public function __construct(private Psr17Factory $psr17) {}
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return $this->psr17->createResponse(404)
                    ->withHeader('Content-Type', 'application/json')
                    ->withBody($this->psr17->createStream('{"error":{"message":"Not found"}}'));
            }
        };

        $triggers = new ComposioTriggers(new ComposioClient($http, $this->psr17, $this->psr17, 'ak_test_key', 'test', null));
        $triggers->deleteInstance('trig_gone');

        $this->addToAssertionCount(1);
    }

    public function testWebhookVerificationLifecycleAndDispatchToProcess(): void
    {
        $secret = 'whsec_' . base64_encode(str_repeat('K', 32));
        $workspaceId = '11111111-1111-4111-8111-111111111111';
        $userId = '22222222-2222-4222-8222-222222222222';
        $processId = '33333333-3333-4333-8333-333333333333';

        // Seed a published process in MissionStore.
        $this->store->create('process', $workspaceId, $userId, 'process:' . $processId, [
            'name' => 'Nouveau prospect',
            'ask' => [['label' => 'Nom du prospect', 'kind' => 'text', 'required' => true]],
            'nodes' => [['id' => 'n1', 'type' => 'start', 'config' => []]],
            'edges' => [],
            'starts' => ['event' => 'call', 'target_mode' => 'fixed', 'on' => 'Prospects', 'mapping' => ['Nom du prospect' => 'sender']],
        ], null, 'published');
        // Update id to deterministic processId for lookup via templates->get().
        $created = $this->store->byKey('process', $workspaceId, 'process:' . $processId);
        self::assertNotNull($created);
        $realProcessId = (string) $created['id'];

        $recorded = [];
        $http = new class ($this->psr17, $recorded) implements ClientInterface {
            public function __construct(private Psr17Factory $psr17, public array &$recorded) {}
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->recorded[] = $request->getMethod() . ' ' . $request->getUri()->getPath();
                if ($request->getMethod() === 'POST') {
                    return $this->psr17->createResponse(200)
                        ->withHeader('Content-Type', 'application/json')
                        ->withBody($this->psr17->createStream((string) json_encode(['trigger_id' => 'trig_live_99'])));
                }
                return $this->psr17->createResponse(200)
                    ->withHeader('Content-Type', 'application/json')
                    ->withBody($this->psr17->createStream((string) json_encode(['status' => 'ok'])));
            }
        };

        $client = new ComposioClient($http, $this->psr17, $this->psr17, 'ak_test', 'test', null);
        $triggers = new ComposioTriggers($client);

        $connection = $this->createMock(ComposioConnectionEntity::class);
        $connection->method('getToolkit')->willReturn('gmail');
        $connection->method('isUsable')->willReturn(true);
        $connection->method('getConnectedAccountId')->willReturn('ca_gmail_1');

        $connRepo = $this->createMock(ComposioConnectionRepositoryInterface::class);
        $connRepo->method('listForUser')->willReturn([$connection]);

        $connService = new ComposioConnectionService(
            new \Composio\Infrastructure\Http\ComposioAccounts($client),
            $connRepo,
            new \Composio\Application\ComposioToolkits([], 'ak_test'),
            new \Composio\Infrastructure\Http\ComposioToolkitDirectory($client),
            $this->createMock(\Doctrine\ORM\EntityManagerInterface::class),
        );

        $user = $this->createMock(UserEntity::class);
        $user->method('getId')->willReturn(new Id($userId));

        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->method('getId')->willReturn(new Id($workspaceId));

        $templates = new ProcessTemplates($this->store);
        $webhooks = new ProcessWebhookService(
            $this->store,
            $templates,
            $this->createMock(ProcessRuns::class),
            new WebhookAnswerMapper(),
            new OperationalAlerts($this->store),
            $this->createMock(WorkFolderRepositoryInterface::class),
            $this->createMock(WorkFolderService::class),
            $this->createMock(UserRepositoryInterface::class),
            $this->createMock(WorkspaceRepositoryInterface::class),
        );

        // 1. Fail-closed when webhook secret is missing or sentinel.
        $unconfigured = new ComposioTriggerService(
            $this->store,
            $triggers,
            $connRepo,
            $connService,
            $templates,
            $webhooks,
            OptionSecretPolicy::SENTINEL,
        );
        $res503 = $unconfigured->handleWebhook($this->signedRequest('{}', $secret, 'msg_0'));
        self::assertSame(503, $res503['http_status']);
        // Upserting a trigger fails closed with ValidationException when webhook_secret is not configured.
        try {
            $unconfigured->upsertForProcess($realProcessId, $workspaceId, $user, 'gmail', 'GMAIL_NEW_GMAIL_MESSAGE');
            self::fail('Expected ValidationException when webhook secret is missing.');
        } catch (\Presentation\Validation\ValidationException $e) {
            self::assertSame('trigger_slug', $e->getParam());
        }

        // 2. Configured service: bind trigger to process, verify O(1) lookup and lifecycle.
        $service = new ComposioTriggerService(
            $this->store,
            $triggers,
            $connRepo,
            $connService,
            $templates,
            $webhooks,
            $secret,
        );

        $binding = $service->upsertForProcess(
            $realProcessId,
            $workspaceId,
            $user,
            'gmail',
            'GMAIL_NEW_GMAIL_MESSAGE',
            'New Gmail message',
            ['labelIds' => 'INBOX'],
            true,
        );
        self::assertSame('trig_live_99', $binding['trigger_id']);
        self::assertSame('active', $binding['status']);

        // 3. Reject invalid signature with 401.
        $badReq = $this->signedRequest('{"metadata":{"trigger_id":"trig_live_99"},"data":{"sender":"Atelier Baoulé"}}', 'whsec_' . base64_encode(str_repeat('X', 32)), 'msg_bad');
        $res401 = $service->handleWebhook($badReq);
        self::assertSame(401, $res401['http_status']);

        // 4. Reject > 1 MiB body with 413.
        $hugeBody = str_repeat('a', ProcessWebhookService::MAX_BODY_BYTES + 10);
        $hugeReq = $this->psr17->createServerRequest(RequestMethod::POST->value, '/api/webhooks/composio')
            ->withBody($this->psr17->createStream($hugeBody));
        $res413 = $service->handleWebhook($hugeReq);
        self::assertSame(413, $res413['http_status']);

        // 5. Unknown trigger_id returns 200 ignored so Composio stops retrying.
        $unknownReq = $this->signedRequest('{"metadata":{"trigger_id":"trig_unknown"},"data":{}}', $secret, 'msg_unk');
        $resIgn = $service->handleWebhook($unknownReq);
        self::assertSame(200, $resIgn['http_status']);
        self::assertSame('ignored', $resIgn['body']['status']);

        // 6. Valid signed event while capture window is active -> 202 captured via ProcessWebhookService!
        $webhooks->startCapture($realProcessId, $workspaceId, $user);
        $goodBody = (string) json_encode([
            'type' => 'gmail_new_gmail_message',
            'metadata' => ['trigger_id' => 'trig_live_99', 'trigger_slug' => 'GMAIL_NEW_GMAIL_MESSAGE'],
            'data' => ['sender' => 'Atelier Baoulé', 'subject' => 'Demande de devis'],
        ]);
        $resCap = $service->handleWebhook($this->signedRequest($goodBody, $secret, 'msg_cap_1'));
        self::assertSame(202, $resCap['http_status']);
        self::assertSame('captured', $resCap['body']['status']);

        // 7. Pausing the trigger ignores incoming events cleanly.
        $paused = $service->setEnabledForProcess($realProcessId, $workspaceId, false);
        self::assertSame('paused', $paused['status']);
        $resPaused = $service->handleWebhook($this->signedRequest($goodBody, $secret, 'msg_paused_1'));
        self::assertSame(200, $resPaused['http_status']);
        self::assertSame('paused', $resPaused['body']['status']);

        // 7b. If the bound process was deleted, handleWebhook catches 404 and returns 200 ignored (no 500 retry loop).
        $service->setEnabledForProcess($realProcessId, $workspaceId, true);
        $templates->delete($realProcessId, $workspaceId);
        $resDeleted = $service->handleWebhook($this->signedRequest($goodBody, $secret, 'msg_deleted_1'));
        self::assertSame(200, $resDeleted['http_status']);
        self::assertSame('ignored', $resDeleted['body']['status']);

        // 8. Removing the trigger deletes remote instance and local binding.
        $service->removeForProcess($realProcessId, $workspaceId);
        self::assertNull($service->getForProcess($realProcessId, $workspaceId));
        self::assertContains('DELETE /api/v3/trigger_instances/manage/trig_live_99', $recorded);
    }

    private function signedRequest(string $body, string $secret, string $msgId): ServerRequestInterface
    {
        $ts = (string) time();
        $rawSecret = base64_decode(substr($secret, 6), true);
        $sig = 'v1,' . base64_encode(hash_hmac('sha256', $msgId . '.' . $ts . '.' . $body, (string) $rawSecret, true));

        return $this->psr17->createServerRequest(RequestMethod::POST->value, '/api/webhooks/composio')
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('webhook-id', $msgId)
            ->withHeader('webhook-timestamp', $ts)
            ->withHeader('webhook-signature', $sig)
            ->withBody($this->psr17->createStream($body));
    }
}
