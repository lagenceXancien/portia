<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use AgentWork\Infrastructure\Persistence\AgentWorkSchema;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\TaskAssignee;
use Presentation\RequestHandlers\ProcessCallRequestHandler;
use Presentation\Services\OperationalAlerts;
use Presentation\Services\ProcessRuns;
use Presentation\Services\ProcessSteps;
use Presentation\Services\ProcessTemplates;
use Presentation\Services\ProcessWebhookService;
use Presentation\Services\TaskNotices;
use Presentation\Services\WebhookAnswerMapper;
use Shared\Infrastructure\Notifications\Notifications;
use Tests\Support\Fixtures;
use User\Domain\Repositories\UserRepositoryInterface;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

/**
 * PR A — Universal HTTP process webhooks:
 * - Flexible auth (Bearer token, X-Portia-Key, ?key=, StandardWebhook / X-Hub-Signature-256 HMAC)
 * - Legacy {"answers": {...}} backward compatibility + arbitrary nested JSON dot-path mapping + AI fallback extraction
 * - Test event capture mode (records sample + extracted JSON paths without launching)
 * - Idempotency deduplication (Idempotency-Key / webhook-id) + burst queue absorption (0 dropped calls)
 * - Target mode: fixed existing folder OR auto-created project named from template
 * - Delivery log (last 50), failure operational alert, and replay with optional answer overrides
 */
final class ProcessWebhookServiceTest extends TestCase
{
    public function testHybridMapperExtractsDotPathsLegacyAnswersAndAiFallback(): void
    {
        $questions = [
            ['label' => 'Nom du prospect', 'type' => 'text'],
            ['label' => 'Secteur', 'type' => 'text'],
            ['label' => 'Appel d’offres', 'type' => 'choice', 'options' => ['Oui', 'Non']],
        ];

        $raw = [
            'form_response' => [
                'answers' => [
                    ['field' => ['ref' => 'company'], 'text' => 'Atelier Baoulé'],
                ],
            ],
            'message' => 'Bonjour, nous sommes une maison de mode ivoirienne et lançons un appel d’offres.',
        ];

        $paths = WebhookAnswerMapper::extractPaths($raw);
        $pathKeys = array_column($paths, 'path');
        self::assertContains('form_response.answers.0.text', $pathKeys);
        self::assertContains('message', $pathKeys);

        $aiCalled = false;
        $mapper = new WebhookAnswerMapper(
            aiExtractor: static function (array $missingQuestions, array $payload) use (&$aiCalled): array {
                $aiCalled = true;
                self::assertSame(['Secteur', 'Appel d’offres'], array_column($missingQuestions, 'label'));
                return [
                    'Secteur' => 'Mode & Luxe',
                    'Appel d’offres' => 'Oui',
                ];
            },
        );

        $mapped = $mapper->map(
            $questions,
            $raw,
            ['Nom du prospect' => 'form_response.answers.0.text'],
            aiFallback: true,
        );

        self::assertTrue($aiCalled);
        self::assertSame('Atelier Baoulé', $mapped['answers']['Nom du prospect']);
        self::assertSame('Mode & Luxe', $mapped['answers']['Secteur']);
        self::assertSame('Oui', $mapped['answers']['Appel d’offres']);
        self::assertSame('path', $mapped['mapped_by']['Nom du prospect']);
        self::assertSame('ai', $mapped['mapped_by']['Secteur']);
        self::assertSame([], $mapped['missing']);
        self::assertSame(
            'Prospect — Atelier Baoulé',
            WebhookAnswerMapper::interpolate('Prospect — {Nom du prospect}', $mapped['answers'], 'Fallback'),
        );
    }

    public function testUniversalWebhookSupportsAuthModesCaptureIdempotencyBurstCreateProjectFailureAndReplay(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $wsId = (string) $workspace->getId();
        $ownerId = (string) $owner->getId();

        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        Notifications::addTo($schema);
        foreach ($schema->toSql($conn->getDatabasePlatform()) as $sql) {
            $conn->executeStatement($sql);
        }

        $store = new MissionStore($conn);
        $templates = new ProcessTemplates($store);
        $notifications = new Notifications($conn);
        $alerts = new OperationalAlerts($store, $notifications);

        $existingFolder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Prospection', $owner);
        $createdProjects = [];

        $foldersRepo = $this->createMock(WorkFolderRepositoryInterface::class);
        $foldersRepo->method('filterByWorkspace')->willReturn($foldersRepo);
        $foldersRepo->method('filterNotTrashed')->willReturn($foldersRepo);
        $foldersRepo->method('filterByType')->willReturn($foldersRepo);
        $foldersRepo->method('search')->willReturn($foldersRepo);
        $foldersRepo->method('getIterator')->willReturnCallback(static fn () => new \ArrayIterator([$existingFolder]));

        $folderService = $this->createMock(WorkFolderService::class);
        $folderService->method('create')->willReturnCallback(
            static function ($space, WorkFolderType $type, string $name, $creator = null, $summary = null, $status = null, $parent = null) use (&$createdProjects, $workspace, $owner) {
                $project = (new WorkFolderEntity($workspace, $type, $name, $creator ?? $owner))->setParent($parent);
                $createdProjects[] = $project;
                return $project;
            },
        );

        $users = $this->createMock(UserRepositoryInterface::class);
        $users->method('ofId')->willReturn($owner);

        $workspaces = $this->createMock(WorkspaceRepositoryInterface::class);
        $workspaces->method('ofId')->willReturn($workspace);

        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $steps = $this->createMock(ProcessSteps::class);
        $steps->method('start')->willReturn([]);
        $steps->method('outcome')->willReturnCallback(static fn (array $node): ?string => $node['type'] === 'start' ? 'next' : null);

        $runs = new ProcessRuns($store, $templates, $steps, $foldersRepo, $folderService, $users, $tasks);
        $mapper = new WebhookAnswerMapper();
        $webhooks = new ProcessWebhookService(
            $store,
            $templates,
            $runs,
            $mapper,
            $alerts,
            $foldersRepo,
            $folderService,
            $users,
            $workspaces,
        );

        // Save a published process with create_project target, dot-path mapping, and either auth mode.
        $process = $templates->save($wsId, $ownerId, [
            'name' => 'Introduction prospect',
            'starts' => [
                'event' => ProcessTemplates::CALL,
                'target_mode' => 'create_project',
                'project_name' => 'Prospect — {Nom du prospect}',
                'auth_mode' => 'either',
                'mapping' => ['Nom du prospect' => 'lead.company'],
                'ai_fallback' => false,
            ],
            'ask' => [['label' => 'Nom du prospect', 'type' => 'text']],
            'nodes' => [
                ['id' => 'start', 'type' => 'start', 'label' => 'Début', 'x' => 0, 'y' => 0, 'config' => []],
                ['id' => 't1', 'type' => 'task', 'label' => 'Qualifier', 'x' => 100, 'y' => 0, 'config' => ['who' => ['type' => 'launcher']]],
                ['id' => 'end', 'type' => 'end', 'label' => 'Fin', 'x' => 200, 'y' => 0, 'config' => []],
            ],
            'edges' => [
                ['from' => 'start', 'to' => 't1', 'port' => 'next'],
                ['from' => 't1', 'to' => 'end', 'port' => 'next'],
            ],
        ]);
        $pid = $process['id'];

        $token = $webhooks->rotateToken($pid, $wsId, $owner);
        $hmacSecret = $webhooks->rotateHmacSecret($pid, $wsId, $owner);
        self::assertStringStartsWith('awp_', $token);
        self::assertStringStartsWith('whsec_', $hmacSecret);

        $handler = new ProcessCallRequestHandler($webhooks);
        $streams = new StreamFactory();
        $makeReq = static function (string $processId, string $body, array $headers = [], array $query = []) use ($streams): ServerRequest {
            $req = (new ServerRequest([], [], "/api/processes/{$processId}/call", 'POST', $streams->createStream($body), ['Content-Type' => 'application/json'] + $headers))
                ->withAttribute('processId', $processId);
            if ($query !== []) {
                $req = $req->withQueryParams($query);
            }
            return $req;
        };

        // 1. Unauthorized call returns 404 (no existence leak).
        $badReq = $makeReq($pid, '{"lead":{"company":"X"}}');
        self::assertSame(404, $handler->handle($badReq)->getStatusCode());

        // 2. Capture mode records raw payload + paths WITHOUT launching a process!
        $webhooks->startCapture($pid, $wsId, $owner);
        $captureReq = $makeReq($pid, json_encode(['lead' => ['company' => 'Maison Kora', 'email' => 'hi@kora.test']], JSON_THROW_ON_ERROR), [], ['key' => $token]);
        $captureRes = $handler->handle($captureReq);
        self::assertSame(202, $captureRes->getStatusCode());
        $captureBody = json_decode((string) $captureRes->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('captured', $captureBody['status']);
        $sample = $webhooks->readCapture($pid, $wsId);
        self::assertNotNull($sample['sample']);
        self::assertContains('lead.company', array_column($sample['sample']['paths'], 'path'));
        self::assertCount(0, $createdProjects);

        // 3. Valid HMAC-signed call (X-Hub-Signature-256) with Idempotency-Key creates project & launches run!
        $body1 = json_encode(['lead' => ['company' => 'Hôtel Lagune']], JSON_THROW_ON_ERROR);
        $sig1 = 'sha256=' . hash_hmac('sha256', $body1, $hmacSecret);
        $hmacReq = $makeReq($pid, $body1, [
            'X-Hub-Signature-256' => $sig1,
            'Idempotency-Key' => 'evt_lagune_0001',
        ]);
        $res1 = $handler->handle($hmacReq);
        self::assertSame(202, $res1->getStatusCode());
        $data1 = json_decode((string) $res1->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('started', $data1['status']);
        self::assertNotEmpty($data1['run_id']);
        self::assertCount(1, $createdProjects);
        self::assertSame('Prospect — Hôtel Lagune', $createdProjects[0]->getName());

        // 4. Duplicate retry with same Idempotency-Key does NOT launch twice!
        $dupRes = $handler->handle($makeReq($pid, $body1, [
            'X-Hub-Signature-256' => $sig1,
            'Idempotency-Key' => 'evt_lagune_0001',
        ]));
        self::assertSame(200, $dupRes->getStatusCode());
        $dupData = json_decode((string) $dupRes->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('duplicate', $dupData['status']);
        self::assertSame($data1['run_id'], $dupData['run_id']);
        self::assertCount(1, $createdProjects);

        // 5. Burst of 5 rapid calls (within same second) -> 0 rejected (no 429!), queued ones drained by AdvanceProcesses!
        for ($i = 1; $i <= 5; $i++) {
            $burstBody = json_encode(['lead' => ['company' => "Prospect Burst {$i}"]], JSON_THROW_ON_ERROR);
            $burstReq = $makeReq($pid, $burstBody, [
                'X-Portia-Key' => $token,
                'Idempotency-Key' => "burst_key_00{$i}",
            ]);
            $burstRes = $handler->handle($burstReq);
            self::assertSame(202, $burstRes->getStatusCode(), "Burst call {$i} must never be dropped with 429");
        }
        $webhooks->drainDue(50);
        // Total projects created: 1 (Hôtel Lagune) + 5 (Burst 1..5) = 6!
        self::assertCount(6, $createdProjects);

        // 6. Failure (missing required answer) records failed delivery, creates OperationalAlert, and can be replayed with override!
        $failBody = json_encode(['unrelated' => 'value'], JSON_THROW_ON_ERROR);
        $failReq = $makeReq($pid, $failBody, [
            'Authorization' => 'Bearer ' . $token,
            'Idempotency-Key' => 'fail_event_0001',
        ]);
        $failRes = $handler->handle($failReq);
        self::assertSame(202, $failRes->getStatusCode());
        $webhooks->drainDue(50);

        $deliveries = $webhooks->deliveries($pid, $wsId, 50);
        $failed = array_values(array_filter($deliveries, static fn (array $d): bool => $d['status'] === 'failed'));
        self::assertCount(1, $failed);
        self::assertSame('invalid_answers', $failed[0]['error_code']);

        // Operational alert raised for process owner!
        $openAlerts = $alerts->openForUser($wsId, $ownerId);
        self::assertCount(1, $openAlerts);
        self::assertSame('webhook_failed', $openAlerts[0]['type']);

        // Replay with edited answer succeeds AND automatically resolves the operational alert!
        $replayed = $webhooks->replay($pid, $wsId, $failed[0]['id'], $owner, ['Nom du prospect' => 'Maison Rejouée']);
        self::assertSame('started', $replayed['status']);
        self::assertNotEmpty($replayed['run_id']);
        self::assertCount(7, $createdProjects);
        self::assertSame('Prospect — Maison Rejouée', $createdProjects[6]->getName());
        self::assertCount(0, $alerts->openForUser($wsId, $ownerId));

        // 7. StandardWebhook signature (webhook-id + webhook-timestamp + webhook-signature) + legacy {"answers": {...}} works!
        $now = (string) time();
        $msgId = 'msg_std_0001';
        $legacyBody = json_encode(['answers' => ['Nom du prospect' => 'Studio Standard']], JSON_THROW_ON_ERROR);
        $rawKey = base64_decode(substr($hmacSecret, 6), true);
        self::assertIsString($rawKey);
        $stdSig = 'v1,' . base64_encode(hash_hmac('sha256', "{$msgId}.{$now}.{$legacyBody}", $rawKey, true));
        $stdReq = $makeReq($pid, $legacyBody, [
            'webhook-id' => $msgId,
            'webhook-timestamp' => $now,
            'webhook-signature' => $stdSig,
        ]);
        $stdRes = $handler->handle($stdReq);
        self::assertSame(202, $stdRes->getStatusCode());
        $webhooks->drainDue(50);
        self::assertCount(8, $createdProjects);
        self::assertSame('Prospect — Studio Standard', $createdProjects[7]->getName());

        // 8. OperationalAlerts deduplicates repeated raises for same subject (only 1 bell row created) and dismisses cleanly.
        $alerts->raise($wsId, OperationalAlerts::CONNECTOR_DISCONNECTED, 'conn-gmail-1', [$ownerId], [
            'title' => 'Gmail déconnecté',
            'summary' => 'Reconnexion requise.',
        ]);
        $countAfterFirst = count($notifications->latest($ownerId, $wsId, 50));
        $alerts->raise($wsId, OperationalAlerts::CONNECTOR_DISCONNECTED, 'conn-gmail-1', [$ownerId], [
            'title' => 'Gmail déconnecté',
            'summary' => 'Reconnexion requise.',
        ]);
        self::assertCount($countAfterFirst, $notifications->latest($ownerId, $wsId, 50), 'Repeated raise must not spam bell');
        $opened = $alerts->openForUser($wsId, $ownerId);
        self::assertCount(1, $opened);
        $alerts->dismiss($opened[0]['id'], $wsId, $ownerId);
        self::assertCount(0, $alerts->openForUser($wsId, $ownerId));

        // 9. Config API handler reads, updates, rotates secrets, and disables cleanly.
        $audience = new \AgentWork\Application\AgentAudience($store);
        $configHandler = new \Presentation\RequestHandlers\Api\Processes\ProcessWebhookConfigRequestHandler($templates, $webhooks, $audience);
        $authedReq = static fn (string $method, array $body = []): ServerRequest => (new ServerRequest([], [], "/api/processes/{$pid}/webhook", $method))
            ->withAttribute(\Workspace\Domain\Entities\WorkspaceEntity::class, $workspace)
            ->withAttribute(\User\Domain\Entities\UserEntity::class, $owner)
            ->withAttribute('id', $pid)
            ->withParsedBody($body);

        $cfgGet = json_decode((string) $configHandler->handle($authedReq('GET'))->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($cfgGet['enabled']);
        self::assertSame('create_project', $cfgGet['target_mode']);
        self::assertTrue($cfgGet['has_token']);
        self::assertTrue($cfgGet['has_hmac']);

        $cfgUpdate = json_decode((string) $configHandler->handle($authedReq('PUT', [
            'enabled' => true,
            'target_mode' => 'fixed',
            'on' => 'Prospection',
            'auth_mode' => 'hmac',
            'ai_fallback' => true,
            'mapping' => ['Nom du prospect' => 'company.name'],
        ]))->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('fixed', $cfgUpdate['target_mode']);
        self::assertSame('hmac', $cfgUpdate['auth_mode']);
        self::assertTrue($cfgUpdate['ai_fallback']);
        self::assertSame(['Nom du prospect' => 'company.name'], $cfgUpdate['mapping']);

        $cfgDisabled = json_decode((string) $configHandler->handle($authedReq('PUT', ['enabled' => false]))->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($cfgDisabled['enabled']);
    }
}
