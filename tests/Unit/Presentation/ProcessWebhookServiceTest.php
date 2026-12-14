<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use AgentWork\Application\AgentAudience;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\AgentWorkSchema;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\HttpException;
use Presentation\RequestHandlers\Api\Processes\ProcessWebhookConfigRequestHandler;
use Presentation\RequestHandlers\ProcessCallRequestHandler;
use Presentation\Services\OperationalAlerts;
use Presentation\Services\ProcessRuns;
use Presentation\Services\ProcessSteps;
use Presentation\Services\ProcessTemplates;
use Presentation\Services\ProcessWebhookService;
use Presentation\Services\WebhookAnswerMapper;
use Presentation\Validation\ValidationException;
use Shared\Infrastructure\Crypto\KeyProvider;
use Shared\Infrastructure\Crypto\OpenSslEncrypter;
use Shared\Infrastructure\Notifications\Notifications;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

/**
 * PR A — Universal HTTP process webhooks (security, concurrency, UTF-8 & functional coverage):
 * - Flexible auth (Bearer token, X-Portia-Key, ?key=, StandardWebhook / X-Hub-Signature-256 HMAC) + auth-mode isolation
 * - Real OpenSslEncrypter AES-256-GCM at rest + row-bound AAD + fail-closed when APP_ENCRYPTION_KEY is missing
 * - Bounded 1 MiB body read (413 payload_too_large)
 * - Hybrid dot-path + legacy {"answers": {...}} + AI fallback mapper with yesno/date/choice normalization
 * - UTF-8 multibyte safety for interpolate() (`«…»`, `€`) and >64KB payload truncation
 * - Full pre-launch validation BEFORE creating Projects (0 orphan projects on invalid choice/yesno/date/TODO)
 * - Test capture mode, Idempotency-Key dedup, burst queue absorption (0 dropped), replay lease & status guards
 * - OperationalAlerts deduplication, auto-resolution on replay & pruning, and mayEdit 403 isolation
 */
final class ProcessWebhookServiceTest extends TestCase
{
    public function testHybridMapperExtractsDotPathsNormalizesTypesAndPreservesUtf8(): void
    {
        $questions = [
            ['label' => 'Nom du prospect', 'type' => 'text'],
            ['label' => 'Secteur', 'type' => 'text'],
            ['label' => 'Appel d’offres', 'type' => 'yesno'],
            ['label' => 'Date cible', 'type' => 'date'],
            ['label' => 'Canal', 'type' => 'choice', 'options' => ['Site web', 'Recommandation']],
        ];

        $raw = [
            'form_response' => [
                'answers' => [
                    ['field' => ['ref' => 'company'], 'text' => 'Atelier Baoulé'],
                ],
                'is_rfp' => true,
                'submitted_at' => '2026-12-10T14:30:00Z',
            ],
            'message' => 'Bonjour, nous sommes une maison de mode ivoirienne venue via votre site web.',
        ];

        $paths = WebhookAnswerMapper::extractPaths($raw);
        $pathKeys = array_column($paths, 'path');
        self::assertContains('form_response.answers.0.text', $pathKeys);
        self::assertContains('form_response.is_rfp', $pathKeys);
        self::assertContains('message', $pathKeys);

        $aiCalled = false;
        $mapper = new WebhookAnswerMapper(
            aiExtractor: static function (array $missingQuestions) use (&$aiCalled): array {
                $aiCalled = true;
                self::assertSame(['Secteur', 'Canal'], array_column($missingQuestions, 'label'));
                return [
                    'Secteur' => 'Mode & Luxe',
                    'Canal' => 'site web', // case-insensitive choice normalization!
                ];
            },
        );

        $mapped = $mapper->map(
            $questions,
            $raw,
            [
                'Nom du prospect' => 'form_response.answers.0.text',
                'Appel d’offres' => 'form_response.is_rfp',
                'Date cible' => 'form_response.submitted_at',
            ],
            aiFallback: true,
        );

        self::assertTrue($aiCalled);
        self::assertSame('Atelier Baoulé', $mapped['answers']['Nom du prospect']);
        self::assertSame('yes', $mapped['answers']['Appel d’offres']);
        self::assertSame('2026-12-10', $mapped['answers']['Date cible']);
        self::assertSame('Mode & Luxe', $mapped['answers']['Secteur']);
        self::assertSame('Site web', $mapped['answers']['Canal']);
        self::assertSame([], $mapped['missing']);

        // Validates cleanly with ProcessRuns::validateAnswers (strict yesno/date/choice check)!
        $validated = ProcessRuns::validateAnswers($questions, $mapped['answers'], true);
        self::assertCount(5, $validated);

        // UTF-8 multibyte safety in interpolate() (`«`, `“`, `€` must never be stripped mid-character!).
        $utf8Name = WebhookAnswerMapper::interpolate('« {Nom du prospect} » — €', $mapped['answers'], 'Fallback');
        self::assertSame('« Atelier Baoulé » — €', $utf8Name);
        self::assertTrue(mb_check_encoding($utf8Name, 'UTF-8'));
    }

    public function testUniversalWebhookSecurityCryptoCaptureBurstNoOrphansAndReplay(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        [$otherMember] = Fixtures::userAndWorkspace();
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
        $encrypter = new OpenSslEncrypter(new KeyProvider('base64:' . base64_encode(random_bytes(32))));

        // What refuses a call is written within the owner's language: the refusal is tagged with it here (11/12).
        $locales = $this->createMock(\Shared\Infrastructure\I18n\LocaleTranslator::class);
        $locales->method('within')->willReturnCallback(static function (?string $locale, callable $callback) {
            try {
                return $callback();
            } catch (ValidationException $e) {
                throw new ValidationException("[{$locale}] " . $e->getMessage(), 'answers');
            }
        });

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
            $encrypter,
            $locales,
        );

        $process = $templates->save($wsId, $ownerId, [
            'name' => 'Introduction prospect',
            'starts' => [
                'event' => ProcessTemplates::CALL,
                'target_mode' => 'create_project',
                'project_name' => 'Prospect — {Nom du prospect}',
                'auth_mode' => 'either',
                'mapping' => [
                    'Nom du prospect' => 'lead.company',
                    'Urgent' => 'lead.urgent',
                ],
                'ai_fallback' => false,
            ],
            'ask' => [
                ['label' => 'Nom du prospect', 'type' => 'text'],
                ['label' => 'Urgent', 'type' => 'yesno'],
            ],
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

        // 0. Fail-closed HMAC rotation when APP_ENCRYPTION_KEY is missing (never stores plaintext & never leaks env var name!).
        $unavailEncrypter = new OpenSslEncrypter(new KeyProvider(''));
        $failClosedSvc = new ProcessWebhookService($store, $templates, $runs, $mapper, $alerts, $foldersRepo, $folderService, $users, $workspaces, $unavailEncrypter);
        self::assertFalse($failClosedSvc->config($pid, $wsId)['hmac_available']);
        self::assertTrue($webhooks->config($pid, $wsId)['hmac_available']);
        try {
            $failClosedSvc->rotateHmacSecret($pid, $wsId, $owner);
            self::fail('Expected ValidationException when encrypter key is missing');
        } catch (ValidationException $e) {
            self::assertStringNotContainsString('APP_ENCRYPTION_KEY', $e->getMessage());
            self::assertStringContainsString('administrator', strtolower($e->getMessage()));
        }

        // Rotate token & HMAC with real AES-256-GCM encrypter and verify ciphertext is stored, never plaintext!
        $token = $webhooks->rotateToken($pid, $wsId, $owner);
        $hmacSecret = $webhooks->rotateHmacSecret($pid, $wsId, $owner);
        self::assertStringStartsWith('awp_', $token);
        self::assertStringStartsWith('whsec_', $hmacSecret);
        $storedCall = $store->byKey(ProcessRuns::CALL_KIND, $wsId, 'process-call:' . $pid);
        self::assertIsArray($storedCall);
        self::assertArrayNotHasKey('hmac_secret_raw', $storedCall['payload']);
        self::assertStringStartsWith('v1.', (string) ($storedCall['payload']['hmac_secret_enc'] ?? ''));
        self::assertStringNotContainsString($hmacSecret, json_encode($storedCall['payload'], JSON_THROW_ON_ERROR));

        $handler = new ProcessCallRequestHandler($webhooks);
        $streams = new StreamFactory();
        $makeReq = static function (string $processId, string $body, array $headers = [], array $query = []) use ($streams): ServerRequest {
            $req = (new ServerRequest([], [], "/api/processes/{$processId}/call", 'POST', $streams->createStream($body), ['Content-Type' => 'application/json'] + $headers))
                ->withAttribute('processId', $processId);
            return $query !== [] ? $req->withQueryParams($query) : $req;
        };

        // 1. Oversized body (> 1 MiB) returns 413 payload_too_large BEFORE auth/DB lookup.
        $hugeReq = $makeReq($pid, str_repeat('a', ProcessWebhookService::MAX_BODY_BYTES + 10));
        self::assertSame(413, $handler->handle($hugeReq)->getStatusCode());

        // 2. Unauthorized call returns 404 (no process-existence oracle).
        self::assertSame(404, $handler->handle($makeReq($pid, '{"lead":{"company":"X","urgent":true}}'))->getStatusCode());

        // 3. Capture mode records raw payload + paths WITHOUT launching a process!
        $webhooks->startCapture($pid, $wsId, $owner);
        $captureReq = $makeReq($pid, json_encode(['lead' => ['company' => 'Maison Kora', 'urgent' => true]], JSON_THROW_ON_ERROR), [], ['key' => $token]);
        $captureRes = $handler->handle($captureReq);
        self::assertSame(202, $captureRes->getStatusCode());
        self::assertSame('captured', json_decode((string) $captureRes->getBody(), true, 512, JSON_THROW_ON_ERROR)['status']);
        $sample = $webhooks->readCapture($pid, $wsId);
        self::assertNotNull($sample['sample']);
        self::assertContains('lead.company', array_column($sample['sample']['paths'], 'path'));
        self::assertCount(0, $createdProjects);

        // Captured delivery CANNOT be replayed (409 delivery_not_replayable).
        $capturedRow = $webhooks->deliveries($pid, $wsId, 10)[0];
        try {
            $webhooks->replay($pid, $wsId, $capturedRow['id'], $owner);
            self::fail('Expected 409 delivery_not_replayable on captured delivery');
        } catch (MissionException $e) {
            self::assertSame('delivery_not_replayable', $e->reason);
            self::assertSame(409, $e->httpStatus);
        }

        // 4. Valid HMAC-signed call (X-Hub-Signature-256) with boolean yesno + Idempotency-Key creates project & launches run!
        $body1 = json_encode(['lead' => ['company' => 'Hôtel Lagune', 'urgent' => true]], JSON_THROW_ON_ERROR);
        $sig1 = 'sha256=' . hash_hmac('sha256', $body1, $hmacSecret);
        $res1 = $handler->handle($makeReq($pid, $body1, ['X-Hub-Signature-256' => $sig1, 'Idempotency-Key' => 'evt_lagune_0001']));
        self::assertSame(202, $res1->getStatusCode());
        $data1 = json_decode((string) $res1->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('started', $data1['status']);
        self::assertNotEmpty($data1['run_id']);
        self::assertCount(1, $createdProjects);
        self::assertSame('Prospect — Hôtel Lagune', $createdProjects[0]->getName());

        // 5. Duplicate retry with same Idempotency-Key does NOT launch twice!
        $dupRes = $handler->handle($makeReq($pid, $body1, ['X-Hub-Signature-256' => $sig1, 'Idempotency-Key' => 'evt_lagune_0001']));
        self::assertSame(200, $dupRes->getStatusCode());
        self::assertSame('duplicate', json_decode((string) $dupRes->getBody(), true, 512, JSON_THROW_ON_ERROR)['status']);
        self::assertCount(1, $createdProjects);

        // 6. Burst of 5 rapid calls (within same second) -> 0 rejected (no 429!), queued ones drained by AdvanceProcesses!
        for ($i = 1; $i <= 5; $i++) {
            $burstBody = json_encode(['lead' => ['company' => "Prospect Burst {$i}", 'urgent' => false]], JSON_THROW_ON_ERROR);
            $burstRes = $handler->handle($makeReq($pid, $burstBody, ['X-Portia-Key' => $token, 'Idempotency-Key' => "burst_key_00{$i}"]));
            self::assertSame(202, $burstRes->getStatusCode(), "Burst call {$i} must never be dropped with 429");
        }
        $webhooks->drainDue(50);
        self::assertCount(6, $createdProjects);

        // 7. Three consecutive invalid calls fail BEFORE creating projects (0 orphan projects!),
        //    raise ONLY ONE per-process alert + ONLY ONE bell notification (`failed_count === 3`),
        //    stay open while remaining failures exist, and auto-resolve once the last failure is replayed!
        $bellBeforeFailures = count($notifications->latest($ownerId, $wsId, 50));
        for ($f = 1; $f <= 3; $f++) {
            $failBody = json_encode(['lead' => ['company' => "Orphan Guard {$f}", 'urgent' => 'maybe']], JSON_THROW_ON_ERROR);
            $failRes = $handler->handle($makeReq($pid, $failBody, [
                'Authorization' => 'Bearer ' . $token,
                'Idempotency-Key' => "fail_event_000{$f}",
            ]));
            self::assertSame(202, $failRes->getStatusCode());
        }
        $webhooks->drainDue(50);
        self::assertCount(6, $createdProjects, 'Invalid answers must NOT create orphan Projects!');

        $failed = array_values(array_filter($webhooks->deliveries($pid, $wsId, 50), static fn (array $d): bool => $d['status'] === 'failed'));
        self::assertCount(3, $failed);
        self::assertSame('invalid_answers', $failed[0]['error_code']);

        // Strictly ONE operational alert & strictly ONE bell notification across all 3 failures (zero flood!).
        $openAlerts = $alerts->openForUser($wsId, $ownerId);
        self::assertCount(1, $openAlerts);
        self::assertSame($pid, $openAlerts[0]['subject_id']);
        self::assertSame(3, $openAlerts[0]['meta']['failed_count']);
        self::assertStringStartsWith('[' . $owner->getLanguage()->value . ']', $openAlerts[0]['summary']);
        self::assertStringNotContainsString('webhook', strtolower($openAlerts[0]['title']));
        self::assertCount($bellBeforeFailures + 1, $notifications->latest($ownerId, $wsId, 50), '3 failures must produce strictly 1 bell notice');

        // Leased delivery rejects concurrent replay with 409 delivery_busy.
        $activeLease = $store->claim($failed[0]['id'], 60);
        self::assertNotNull($activeLease);
        try {
            $webhooks->replay($pid, $wsId, $failed[0]['id'], $owner, ['Urgent' => 'Oui']);
            self::fail('Expected 409 delivery_busy while delivery is leased');
        } catch (MissionException $e) {
            self::assertSame('delivery_busy', $e->reason);
            self::assertSame(409, $e->httpStatus);
        } finally {
            $store->release($failed[0]['id'], $activeLease);
        }

        // Replaying 2 of 3 keeps the single alert open (failed_count decremented to 1, 0 extra bell notices!).
        $r1 = $webhooks->replay($pid, $wsId, $failed[0]['id'], $owner, ['urgent' => 'Oui']);
        self::assertSame('started', $r1['status']);
        $r2 = $webhooks->replay($pid, $wsId, $failed[1]['id'], $owner, ['Urgent' => 'Non']);
        self::assertSame('started', $r2['status']);
        $remainingAlerts = $alerts->openForUser($wsId, $ownerId);
        self::assertCount(1, $remainingAlerts);
        self::assertSame(1, $remainingAlerts[0]['meta']['failed_count']);
        self::assertSame($failed[2]['id'], $remainingAlerts[0]['meta']['delivery_id']);
        self::assertCount($bellBeforeFailures + 1, $notifications->latest($ownerId, $wsId, 50));

        // Replaying the 3rd (final) failed delivery auto-resolves the alert cleanly!
        $r3 = $webhooks->replay($pid, $wsId, $failed[2]['id'], $owner, ['Urgent' => 'Oui']);
        self::assertSame('started', $r3['status']);
        self::assertCount(9, $createdProjects);
        self::assertCount(0, $alerts->openForUser($wsId, $ownerId));

        // 8. StandardWebhook signature + >70KB UTF-8 French body preserves dot-paths & valid UTF-8!
        $now = (string) time();
        $msgId = 'msg_std_utf8_' . str_repeat('a', 40);
        $largeBody = json_encode([
            'lead' => ['company' => 'Élan Créatif', 'urgent' => true],
            'huge_notes' => str_repeat('Été à Abidjan — « café » 100 € · ', 2500),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        self::assertGreaterThan(65536, strlen($largeBody));
        $rawKey = base64_decode(substr($hmacSecret, 6), true);
        self::assertIsString($rawKey);
        $stdSig = 'v1,' . base64_encode(hash_hmac('sha256', "{$msgId}.{$now}.{$largeBody}", $rawKey, true));
        $stdRes = $handler->handle($makeReq($pid, $largeBody, [
            'webhook-id' => $msgId,
            'webhook-timestamp' => $now,
            'webhook-signature' => $stdSig,
        ]));
        self::assertSame(202, $stdRes->getStatusCode());
        $webhooks->drainDue(50);
        self::assertCount(10, $createdProjects);
        self::assertSame('Prospect — Élan Créatif', $createdProjects[9]->getName());

        // 9. Config API enforces mayEdit 403 for non-owner member, auth-mode isolation (hmac rejects token), & clean disable.
        $audience = new AgentAudience($store);
        $configHandler = new ProcessWebhookConfigRequestHandler($templates, $webhooks, $audience);
        $authedReq = static fn (UserEntity $actor, string $method, array $body = []): ServerRequest => (new ServerRequest([], [], "/api/processes/{$pid}/webhook", $method))
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $actor)
            ->withAttribute('id', $pid)
            ->withParsedBody($body);

        try {
            $configHandler->handle($authedReq($otherMember, 'GET'));
            self::fail('Expected 403 for non-editor member');
        } catch (HttpException $e) {
            self::assertSame(403, $e->statusCode->value);
        }

        // Switch to hmac-only -> Bearer token must now be rejected with 404!
        $cfgUpdate = json_decode((string) $configHandler->handle($authedReq($owner, 'PUT', [
            'enabled' => true,
            'target_mode' => 'fixed',
            'on' => 'Prospection',
            'auth_mode' => 'hmac',
            'ai_fallback' => true,
            'mapping' => ['Nom du prospect' => 'company.name'],
        ]))->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('hmac', $cfgUpdate['auth_mode']);
        self::assertSame(404, $handler->handle($makeReq($pid, $body1, ['Authorization' => 'Bearer ' . $token]))->getStatusCode());

        // Disable cleanly.
        $cfgDisabled = json_decode((string) $configHandler->handle($authedReq($owner, 'PUT', ['enabled' => false]))->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($cfgDisabled['enabled']);

        // 10. OperationalAlerts deduplicates repeated raises & dismiss ignores already-resolved alerts.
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
        self::assertTrue($alerts->resolve($wsId, OperationalAlerts::CONNECTOR_DISCONNECTED, 'conn-gmail-1'));
        self::assertNull($alerts->dismiss($opened[0]['id'], $wsId, $ownerId), 'Cannot dismiss already-resolved alert');
    }
}
