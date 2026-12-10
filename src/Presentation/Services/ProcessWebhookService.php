<?php

declare(strict_types=1);

namespace Presentation\Services;

use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Presentation\Validation\StandardWebhook;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ServerRequestInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Crypto\EncrypterInterface;
use Throwable;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

/**
 * Universal incoming webhook & event trigger engine for Portia processes (PR A).
 *
 * Capabilities:
 * - Multi-mode auth: Bearer token / `X-Portia-Key` / `?key=`, StandardWebhook or `X-Hub-Signature-256` HMAC, or either.
 * - Test capture mode (`startCapture` / `readCapture`): stores sample JSON + extracted dot-paths without launching.
 * - Durable idempotency (`Idempotency-Key`, `webhook-id`, `X-Delivery-Id`) + burst queue absorption (0 dropped calls).
 * - Flexible destination: fixed existing folder (`target_mode = fixed`) OR auto-created Project (`target_mode = create_project`).
 * - Hybrid deterministic + optional AI extraction via `WebhookAnswerMapper`.
 * - Delivery log (last 50 per process), actionable failure alerts via `OperationalAlerts`, and 1-click replay.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 */
final class ProcessWebhookService
{
    public const DELIVERY_KIND = 'process_webhook_delivery';
    public const CAPTURE_KIND = 'process_webhook_capture';
    public const MAX_DELIVERIES = 50;
    public const BURST_PER_MINUTE = 60;
    public const CAPTURE_TTL = 300;
    private const IMMEDIATE_BURST_CAP = 3;
    private const IMMEDIATE_WINDOW_SECONDS = 2;
    private const MAX_STORED_PAYLOAD_BYTES = 32768;

    public function __construct(
        private MissionStore $store,
        private ProcessTemplates $templates,
        private ProcessRuns $runs,
        private WebhookAnswerMapper $mapper,
        private OperationalAlerts $alerts,
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderService $folderService,
        private UserRepositoryInterface $users,
        private WorkspaceRepositoryInterface $workspaces,
        private ?EncrypterInterface $encrypter = null,
    ) {
    }

    /** Rotates the Bearer / header / query token (`awp_…`), shown once; shares the `process_call` record. */
    public function rotateToken(string $processId, string $workspaceId, UserEntity $user): string
    {
        $row = $this->templates->get($processId, $workspaceId, true);
        if ((string) (((array) ($row['payload']['starts'] ?? []))['event'] ?? '') !== ProcessTemplates::CALL) {
            throw new ValidationException(__('This process does not start from a webhook yet.'), 'id');
        }
        $token = 'awp_' . bin2hex(random_bytes(24));
        $record = $this->callRecord($processId, $workspaceId, (string) $user->getId());
        $record['payload']['token_hash'] = hash('sha256', $token);
        $record['payload']['hint'] = substr($token, -4);
        $record['payload']['token_created_at'] = time();
        $this->store->save($record);

        return $token;
    }

    /** Rotates the HMAC signing secret (`whsec_…`), shown once and encrypted at rest when an encrypter is available. */
    public function rotateHmacSecret(string $processId, string $workspaceId, UserEntity $user): string
    {
        $row = $this->templates->get($processId, $workspaceId, true);
        if ((string) (((array) ($row['payload']['starts'] ?? []))['event'] ?? '') !== ProcessTemplates::CALL) {
            throw new ValidationException(__('This process does not start from a webhook yet.'), 'id');
        }
        $secret = 'whsec_' . base64_encode(random_bytes(32));
        $record = $this->callRecord($processId, $workspaceId, (string) $user->getId());
        if ($this->encrypter !== null) {
            $record['payload']['hmac_secret_enc'] = $this->encrypter->encrypt($secret, 'process-webhook-hmac:' . $processId);
            unset($record['payload']['hmac_secret_raw']);
        } else {
            $record['payload']['hmac_secret_raw'] = $secret;
            unset($record['payload']['hmac_secret_enc']);
        }
        $record['payload']['hmac_hint'] = substr($secret, -4);
        $record['payload']['hmac_created_at'] = time();
        $this->store->save($record);

        return $secret;
    }

    /** Opens a 5-minute capture window so the next incoming webhook is recorded as a test sample without launching. */
    public function startCapture(string $processId, string $workspaceId, UserEntity $user): array
    {
        $this->templates->get($processId, $workspaceId, true);
        $key = 'process-webhook-capture:' . $processId;
        $now = time();
        $payload = [
            'process_id' => $processId,
            'listening_until' => $now + self::CAPTURE_TTL,
            'started_at' => $now,
            'sample' => null,
        ];
        $record = $this->store->byKey(self::CAPTURE_KIND, $workspaceId, $key);
        if ($record === null) {
            $this->store->create(self::CAPTURE_KIND, $workspaceId, (string) $user->getId(), $key, $payload, $processId, 'active');
        } else {
            $record['payload'] = $payload;
            $record['status'] = 'active';
            $this->store->save($record);
        }

        return $this->readCapture($processId, $workspaceId);
    }

    /** @return array{listening: bool, listening_until: ?int, sample: ?array<string, mixed>} */
    public function readCapture(string $processId, string $workspaceId): array
    {
        $record = $this->store->byKey(self::CAPTURE_KIND, $workspaceId, 'process-webhook-capture:' . $processId);
        if ($record === null) {
            return ['listening' => false, 'listening_until' => null, 'sample' => null];
        }
        $until = (int) ($record['payload']['listening_until'] ?? 0);
        $sample = is_array($record['payload']['sample'] ?? null) ? $record['payload']['sample'] : null;

        return [
            'listening' => $sample === null && $until > time(),
            'listening_until' => $until > 0 ? $until : null,
            'sample' => $sample,
        ];
    }

    /** Reads the current webhook configuration, key hints, path, and capture state for the Process panel. */
    public function config(string $processId, string $workspaceId): array
    {
        $row = $this->templates->get($processId, $workspaceId, true);
        $starts = (array) ($row['payload']['starts'] ?? []);
        $isCall = ($starts['event'] ?? '') === ProcessTemplates::CALL;
        $call = $this->store->byKey(ProcessRuns::CALL_KIND, $workspaceId, 'process-call:' . $processId);
        $callPayload = (array) ($call['payload'] ?? []);

        return [
            'enabled' => $isCall,
            'path' => '/api/processes/' . $processId . '/call',
            'target_mode' => (string) ($starts['target_mode'] ?? 'fixed'),
            'on' => (string) ($starts['on'] ?? ''),
            'project_name' => (string) ($starts['project_name'] ?? ''),
            'auth_mode' => (string) ($starts['auth_mode'] ?? 'token'),
            'mapping' => is_array($starts['mapping'] ?? null) ? $starts['mapping'] : [],
            'ai_fallback' => ($starts['ai_fallback'] ?? false) === true,
            'has_token' => is_string($callPayload['token_hash'] ?? null) && $callPayload['token_hash'] !== '',
            'token_hint' => (string) ($callPayload['hint'] ?? ''),
            'has_hmac' => is_string($callPayload['hmac_secret_enc'] ?? null) || is_string($callPayload['hmac_secret_raw'] ?? null),
            'hmac_hint' => (string) ($callPayload['hmac_hint'] ?? ''),
            'capture' => $this->readCapture($processId, $workspaceId),
        ];
    }

    /**
     * Receives an external HTTP webhook request on `POST /api/processes/{processId}/call`.
     *
     * @return array{http_status: int, body: array<string, mixed>}
     */
    public function receive(string $processId, ServerRequestInterface $request): array
    {
        try {
            $row = $this->store->get($processId);
        } catch (Throwable) {
            throw new MissionException('process_not_found', 404);
        }
        if ($row['kind'] !== ProcessTemplates::KIND || $row['status'] === 'deleted' || $row['status'] === ProcessTemplates::DRAFT) {
            throw new MissionException('process_not_found', 404);
        }

        $workspaceId = (string) $row['workspace_id'];
        $starts = (array) ($row['payload']['starts'] ?? []);
        $call = $this->store->byKey(ProcessRuns::CALL_KIND, $workspaceId, 'process-call:' . $processId);
        $rawBody = (string) $request->getBody();

        $authMode = (string) ($starts['auth_mode'] ?? 'token');
        if ($call === null || !$this->authenticate($call, $authMode, $request, $rawBody)) {
            throw new MissionException('process_not_found', 404);
        }
        if (($starts['event'] ?? '') !== ProcessTemplates::CALL) {
            throw new MissionException('process_not_called', 409);
        }

        $trimmed = trim($rawBody);
        $decoded = $trimmed === '' ? [] : json_decode($trimmed, true);
        if (!is_array($decoded)) {
            return ['http_status' => 422, 'body' => ['code' => 'invalid_json_body']];
        }

        $idempotencyKey = $this->extractIdempotencyKey($request);
        $source = $this->detectSource($request);

        return $this->ingest($row, $call, $decoded, $source, $idempotencyKey);
    }

    /**
     * Entry point for already-authenticated internal/connector triggers (e.g. Composio v3 webhook in PR C).
     *
     * @param array<string, mixed> $rawPayload
     * @return array{http_status: int, body: array<string, mixed>}
     */
    public function receiveFromTrigger(
        string $processId,
        string $workspaceId,
        array $rawPayload,
        string $source,
        string $idempotencyKey = '',
        bool $queueOnly = false,
    ): array {
        $row = $this->templates->get($processId, $workspaceId);
        $call = $this->callRecord($processId, $workspaceId, (string) $row['owner_id']);

        return $this->ingest($row, $call, $rawPayload, $source, $idempotencyKey, $queueOnly);
    }

    /** Drains queued webhook deliveries (called each minute by `AdvanceProcesses`). */
    public function drainDue(int $limit = 50): int
    {
        $processed = 0;
        foreach ($this->store->due(self::DELIVERY_KIND, max(1, min($limit, 100))) as $delivery) {
            $lease = $this->store->claim($delivery['id'], 120);
            if ($lease === null) {
                continue;
            }
            try {
                $fresh = $this->store->get($delivery['id']);
                if (($fresh['status'] ?? '') !== 'pending') {
                    continue;
                }
                $this->executeDelivery($fresh);
                $processed++;
            } catch (Throwable $error) {
                error_log('webhook delivery ' . $delivery['id'] . ': ' . $error->getMessage());
            } finally {
                $this->store->release($delivery['id'], $lease);
            }
        }

        return $processed;
    }

    /**
     * Replays a failed (or queued) delivery, optionally merging user-edited launch answers.
     * On success, automatically resolves the associated `webhook_failed` OperationalAlert.
     *
     * @param null|array<string, string> $overrideAnswers
     * @return array<string, mixed>
     */
    public function replay(
        string $processId,
        string $workspaceId,
        string $deliveryId,
        UserEntity $actor,
        ?array $overrideAnswers = null,
    ): array {
        $delivery = $this->store->get($deliveryId, $workspaceId);
        if ($delivery['kind'] !== self::DELIVERY_KIND || $delivery['parent_id'] !== $processId) {
            throw new MissionException('delivery_not_found', 404);
        }
        if ($overrideAnswers !== null) {
            $clean = [];
            foreach ($overrideAnswers as $k => $v) {
                if (is_string($k) && is_scalar($v) && trim((string) $v) !== '') {
                    $clean[trim($k)] = trim((string) $v);
                }
            }
            $delivery['payload']['override_answers'] = $clean;
        }
        $delivery['payload']['replayed_by'] = (string) $actor->getId();
        $delivery['payload']['replayed_at'] = time();
        $delivery['status'] = 'pending';
        $delivery = $this->store->save($delivery);

        $updated = $this->executeDelivery($delivery);

        return $this->deliveryView($updated);
    }

    /**
     * Returns the latest deliveries for a process (newest first, up to 50).
     *
     * @return list<array<string, mixed>>
     */
    public function deliveries(string $processId, string $workspaceId, int $limit = self::MAX_DELIVERIES): array
    {
        $rows = $this->store->list(self::DELIVERY_KIND, $workspaceId, $processId, max(1, min($limit, self::MAX_DELIVERIES)));

        return array_map($this->deliveryView(...), $rows);
    }

    /**
     * Core ingestion pipeline shared by HTTP webhooks and Composio triggers.
     *
     * @param array<string, mixed> $processRow
     * @param array<string, mixed> $callRecord
     * @param array<string, mixed> $decoded
     * @return array{http_status: int, body: array<string, mixed>}
     */
    private function ingest(
        array $processRow,
        array $callRecord,
        array $decoded,
        string $source,
        string $idempotencyKey,
        bool $queueOnly = false,
    ): array {
        $processId = (string) $processRow['id'];
        $workspaceId = (string) $processRow['workspace_id'];
        $ownerId = (string) ($processRow['owner_id'] ?? '');
        $now = time();

        // 1. Capture mode: store sample + extracted JSON paths without launching.
        $capture = $this->store->byKey(self::CAPTURE_KIND, $workspaceId, 'process-webhook-capture:' . $processId);
        if ($capture !== null && ($capture['payload']['sample'] ?? null) === null && (int) ($capture['payload']['listening_until'] ?? 0) > $now) {
            $bounded = $this->boundPayload($decoded);
            $paths = WebhookAnswerMapper::extractPaths($bounded);
            $capture['payload']['sample'] = [
                'received_at' => $now,
                'source' => $source,
                'payload' => $bounded,
                'paths' => $paths,
            ];
            $capture['status'] = 'captured';
            $this->store->save($capture);

            $this->recordDelivery($processId, $workspaceId, $ownerId, 'capture:' . bin2hex(random_bytes(8)), [
                'process_id' => $processId,
                'source' => $source,
                'received_at' => $now,
                'raw_payload' => $bounded,
                'paths' => $paths,
            ], 'captured');
            $this->pruneDeliveries($processId, $workspaceId);

            return [
                'http_status' => 202,
                'body' => ['status' => 'captured', 'paths' => $paths],
            ];
        }

        // 2. Idempotency check (explicit Idempotency-Key / webhook-id / X-Delivery-Id).
        if ($idempotencyKey !== '') {
            $dedupKey = 'delivery:' . $processId . ':idemp:' . $idempotencyKey;
            $existing = $this->store->byKey(self::DELIVERY_KIND, $workspaceId, $dedupKey);
            if ($existing !== null) {
                return [
                    'http_status' => 200,
                    'body' => [
                        'status' => 'duplicate',
                        'delivery_id' => (string) $existing['id'],
                        'run_id' => $existing['payload']['run_id'] ?? null,
                    ],
                ];
            }
        } else {
            $dedupKey = 'delivery:' . $processId . ':' . bin2hex(random_bytes(12));
        }

        // 3. Sliding 60-second anti-abuse window + burst detection.
        $timestamps = array_values(array_filter(
            (array) ($callRecord['payload']['recent_calls'] ?? []),
            static fn (mixed $ts): bool => is_int($ts) && ($now - $ts) < 60,
        ));
        if (count($timestamps) >= self::BURST_PER_MINUTE) {
            throw new MissionException('process_rate_limited', 429);
        }
        $veryRecent = count(array_filter($timestamps, static fn (int $ts): bool => ($now - $ts) < self::IMMEDIATE_WINDOW_SECONDS));
        $timestamps[] = $now;
        $callRecord['payload']['recent_calls'] = $timestamps;
        $callRecord['payload']['last_called_at'] = $now;
        $this->store->save($callRecord);

        // 4. Persist durable delivery row BEFORE running so bursts / errors never drop an incoming event.
        $bounded = $this->boundPayload($decoded);
        $delivery = $this->recordDelivery($processId, $workspaceId, $ownerId, $dedupKey, [
            'process_id' => $processId,
            'source' => $source,
            'idempotency_key' => $idempotencyKey,
            'received_at' => $now,
            'raw_payload' => $bounded,
        ], 'pending');
        $this->pruneDeliveries($processId, $workspaceId);

        // 5. Execute immediately when below immediate burst cap; queue cleanly when bursting!
        if ($queueOnly || $veryRecent >= self::IMMEDIATE_BURST_CAP) {
            return [
                'http_status' => 202,
                'body' => [
                    'delivery_id' => (string) $delivery['id'],
                    'status' => 'queued',
                ],
            ];
        }

        $lease = $this->store->claim($delivery['id'], 120);
        try {
            $updated = $this->executeDelivery($delivery);
        } finally {
            if ($lease !== null) {
                $this->store->release($delivery['id'], $lease);
            }
        }

        $body = [
            'delivery_id' => (string) $updated['id'],
            'status' => (string) $updated['status'],
        ];
        if (!empty($updated['payload']['run_id'])) {
            $body['run_id'] = (string) $updated['payload']['run_id'];
        }
        if (!empty($updated['payload']['folder_id'])) {
            $body['folder_id'] = (string) $updated['payload']['folder_id'];
        }
        if ($updated['status'] === 'failed') {
            $body['error_code'] = (string) ($updated['payload']['error_code'] ?? 'launch_failed');
            $body['error_message'] = (string) ($updated['payload']['error_message'] ?? '');
        }

        return ['http_status' => 202, 'body' => $body];
    }

    /** Executes one persisted delivery record: maps answers, resolves/creates target folder, launches run or records failure alert. */
    private function executeDelivery(array $delivery): array
    {
        $processId = (string) ($delivery['payload']['process_id'] ?? $delivery['parent_id'] ?? '');
        $workspaceId = (string) $delivery['workspace_id'];

        try {
            $row = $this->templates->get($processId, $workspaceId);
            $process = (array) ($row['payload'] ?? []);
            $starts = (array) ($process['starts'] ?? []);
            $questions = array_values(array_filter((array) ($process['ask'] ?? []), 'is_array'));
            $rawPayload = is_array($delivery['payload']['raw_payload'] ?? null) ? $delivery['payload']['raw_payload'] : [];

            $mapped = $this->mapper->map(
                $questions,
                $rawPayload,
                is_array($starts['mapping'] ?? null) ? $starts['mapping'] : [],
                ($starts['ai_fallback'] ?? false) === true,
            );
            $answers = $mapped['answers'];
            $override = is_array($delivery['payload']['override_answers'] ?? null) ? $delivery['payload']['override_answers'] : [];
            foreach ($override as $k => $v) {
                if (is_string($k) && is_scalar($v) && trim((string) $v) !== '') {
                    $answers[$k] = trim((string) $v);
                }
            }

            $delivery['payload']['mapped_answers'] = $answers;
            $delivery['payload']['mapped_by'] = $mapped['mapped_by'];
            $delivery['payload']['missing'] = array_values(array_filter(
                $mapped['missing'],
                static fn (string $label): bool => !isset($answers[$label]),
            ));

            // Validate answers BEFORE creating a new project so a failed payload never leaves an empty orphan project!
            $missingRequired = [];
            foreach ($questions as $q) {
                $label = trim((string) ($q['label'] ?? ''));
                if ($label !== '' && trim((string) ($answers[$label] ?? '')) === '') {
                    $missingRequired[] = $label;
                }
            }
            if ($missingRequired !== []) {
                throw new ValidationException(
                    __('Missing launch answers: :fields', [':fields' => implode(', ', $missingRequired)]),
                    'answers',
                );
            }

            $launcher = $this->author($row);
            $folder = $this->resolveTargetFolder($workspaceId, $starts, $answers, (string) ($process['name'] ?? ''), $launcher);
            $launcher ??= $folder?->getOwner();
            if ($folder === null || $launcher === null) {
                throw new MissionException('process_folder_not_found', 409);
            }

            $run = $this->runs->launch($processId, $folder, $launcher, answers: $answers, called: true);

            $delivery['status'] = 'started';
            $delivery['payload']['run_id'] = (string) $run['id'];
            $delivery['payload']['folder_id'] = (string) $folder->getId();
            $delivery['payload']['folder_name'] = $folder->getName();
            $delivery['payload']['started_at'] = time();
            unset($delivery['payload']['error_code'], $delivery['payload']['error_message']);
            $delivery = $this->store->save($delivery);

            // Auto-resolve any previous webhook_failed operational alert for this delivery.
            $this->alerts->resolve($workspaceId, OperationalAlerts::WEBHOOK_FAILED, (string) $delivery['id']);

            return $delivery;
        } catch (Throwable $error) {
            $code = match (true) {
                $error instanceof ValidationException => 'invalid_answers',
                $error instanceof InsufficientCreditsException => 'insufficient_credits',
                $error instanceof MissionException => $error->reason,
                default => 'launch_failed',
            };
            $message = $this->humanFailureMessage($error, $code);

            $delivery['status'] = 'failed';
            $delivery['payload']['error_code'] = $code;
            $delivery['payload']['error_message'] = $message;
            $delivery['payload']['failed_at'] = time();
            $delivery = $this->store->save($delivery);

            $this->raiseFailureAlert($workspaceId, $processId, $delivery, $message);

            return $delivery;
        }
    }

    /**
     * Resolves either the fixed destination folder (`target_mode = 'fixed'`) or creates a new Project
     * (`target_mode = 'create_project'`, optionally nested under a Team folder if `on` names one).
     *
     * @param array<string, mixed> $starts
     * @param array<string, string> $answers
     */
    private function resolveTargetFolder(
        string $workspaceId,
        array $starts,
        array $answers,
        string $processName,
        ?UserEntity $launcher,
    ): ?WorkFolderEntity {
        $mode = (string) ($starts['target_mode'] ?? 'fixed');
        $folderPath = trim((string) ($starts['on'] ?? ''));

        if ($mode !== 'create_project') {
            return $this->folderAt($workspaceId, $folderPath);
        }

        $workspace = $this->workspaces->ofId(new Id($workspaceId));
        $owner = $launcher ?? $workspace->getOwner();
        $parent = null;
        if ($folderPath !== '') {
            $candidate = $this->folderAt($workspaceId, $folderPath);
            if ($candidate !== null && $candidate->getType() === WorkFolderType::TEAM) {
                $parent = $candidate;
            }
        }
        $fallback = ($processName !== '' ? $processName : __('New project')) . ' — ' . date('d/m/Y H:i');
        $name = WebhookAnswerMapper::interpolate((string) ($starts['project_name'] ?? ''), $answers, $fallback);

        return $this->folderService->create($workspace, WorkFolderType::PROJECT, $name, $owner, parent: $parent);
    }

    private function raiseFailureAlert(string $workspaceId, string $processId, array $delivery, string $message): void
    {
        try {
            $row = $this->templates->get($processId, $workspaceId, true);
            $processName = (string) ($row['payload']['name'] ?? __('Process'));
            $recipientId = (string) ($row['owner_id'] ?? $delivery['owner_id'] ?? '');
            if ($recipientId === '') {
                return;
            }
            $this->alerts->raise($workspaceId, OperationalAlerts::WEBHOOK_FAILED, (string) $delivery['id'], [$recipientId], [
                'title' => __('Webhook failed · :name', [':name' => $processName]),
                'summary' => $message,
                'href' => '/app/tasks',
                'action_label' => __('Replay'),
                'meta' => [
                    'process_id' => $processId,
                    'process_name' => $processName,
                    'delivery_id' => (string) $delivery['id'],
                    'error_code' => (string) ($delivery['payload']['error_code'] ?? ''),
                    'missing' => (array) ($delivery['payload']['missing'] ?? []),
                    'mapped_answers' => (array) ($delivery['payload']['mapped_answers'] ?? []),
                    'source' => (string) ($delivery['payload']['source'] ?? 'webhook'),
                ],
            ]);
        } catch (Throwable $error) {
            error_log('webhook failure alert: ' . $error->getMessage());
        }
    }

    private function authenticate(array $callRecord, string $authMode, ServerRequestInterface $request, string $rawBody): bool
    {
        $tokenOk = false;
        $hmacOk = false;

        if ($authMode === 'token' || $authMode === 'either') {
            $token = $this->extractToken($request);
            $hash = $callRecord['payload']['token_hash'] ?? null;
            $tokenOk = is_string($hash) && $hash !== '' && $token !== '' && hash_equals($hash, hash('sha256', $token));
        }

        if ($authMode === 'hmac' || $authMode === 'either') {
            $secret = $this->decryptHmacSecret($callRecord);
            if ($secret !== '') {
                $hmacOk = $this->verifyHmac($request, $rawBody, $secret);
            }
        }

        return match ($authMode) {
            'hmac' => $hmacOk,
            'either' => $tokenOk || $hmacOk,
            default => $tokenOk,
        };
    }

    private function extractToken(ServerRequestInterface $request): string
    {
        if (preg_match('/\ABearer[ \t]+(\S+)\z/Di', $request->getHeaderLine('Authorization'), $match) === 1) {
            return $match[1];
        }
        $headerKey = trim($request->getHeaderLine('X-Portia-Key'));
        if ($headerKey !== '') {
            return $headerKey;
        }
        $query = $request->getQueryParams();
        $queryKey = is_string($query['key'] ?? null) ? trim($query['key']) : '';

        return $queryKey;
    }

    private function verifyHmac(ServerRequestInterface $request, string $rawBody, string $secret): bool
    {
        // 1. Standard Webhooks (webhook-id + webhook-timestamp + webhook-signature).
        if ($request->hasHeader('webhook-signature') && $request->hasHeader('webhook-id') && $request->hasHeader('webhook-timestamp')) {
            try {
                (new StandardWebhook($secret))->verify($request, $rawBody);
                return true;
            } catch (Throwable) {
                return false;
            }
        }

        // 2. Classic HMAC-SHA256 hex header (`X-Hub-Signature-256` or `X-Signature-256`).
        $sigHeader = trim($request->getHeaderLine('X-Hub-Signature-256') ?: $request->getHeaderLine('X-Signature-256'));
        if ($sigHeader === '') {
            return false;
        }
        $provided = str_starts_with(strtolower($sigHeader), 'sha256=') ? substr($sigHeader, 7) : $sigHeader;
        if ($provided === '') {
            return false;
        }
        $expectedHex = hash_hmac('sha256', $rawBody, $secret);
        if (hash_equals($expectedHex, strtolower($provided))) {
            return true;
        }
        $expectedB64 = base64_encode(hash_hmac('sha256', $rawBody, $secret, true));

        return hash_equals($expectedB64, $provided);
    }

    private function decryptHmacSecret(array $callRecord): string
    {
        $processId = (string) ($callRecord['payload']['process_id'] ?? '');
        $enc = $callRecord['payload']['hmac_secret_enc'] ?? null;
        if (is_string($enc) && $enc !== '' && $this->encrypter !== null) {
            try {
                return $this->encrypter->decrypt($enc, 'process-webhook-hmac:' . $processId);
            } catch (Throwable) {
                return '';
            }
        }
        $raw = $callRecord['payload']['hmac_secret_raw'] ?? null;

        return is_string($raw) ? $raw : '';
    }

    private function extractIdempotencyKey(ServerRequestInterface $request): string
    {
        foreach (['Idempotency-Key', 'webhook-id', 'X-Delivery-Id'] as $header) {
            $value = trim($request->getHeaderLine($header));
            if ($value !== '' && preg_match('/^[A-Za-z0-9_.:-]{4,128}$/D', $value) === 1) {
                return $value;
            }
        }

        return '';
    }

    private function detectSource(ServerRequestInterface $request): string
    {
        $ua = strtolower(trim($request->getHeaderLine('User-Agent')));
        foreach (['typeform', 'tally', 'stripe', 'hubspot', 'zapier', 'make', 'n8n', 'calendly', 'shopify', 'webflow', 'composio'] as $known) {
            if (str_contains($ua, $known)) {
                return $known;
            }
        }

        return 'http';
    }

    private function callRecord(string $processId, string $workspaceId, string $userId): array
    {
        $key = 'process-call:' . $processId;
        $record = $this->store->byKey(ProcessRuns::CALL_KIND, $workspaceId, $key);
        if ($record !== null) {
            return $record;
        }

        return $this->store->create(
            ProcessRuns::CALL_KIND,
            $workspaceId,
            $userId,
            $key,
            ['process_id' => $processId, 'created_at' => time()],
            $processId,
            'active',
        );
    }

    private function recordDelivery(string $processId, string $workspaceId, string $ownerId, string $dedupKey, array $payload, string $status): array
    {
        $record = $this->store->create(self::DELIVERY_KIND, $workspaceId, $ownerId, $dedupKey, $payload, $processId, $status);
        if ($status === 'pending') {
            $record['next_at'] = time();
            $record = $this->store->save($record);
        }

        return $record;
    }

    private function pruneDeliveries(string $processId, string $workspaceId): void
    {
        $all = $this->store->list(self::DELIVERY_KIND, $workspaceId, $processId, 100);
        if (count($all) <= self::MAX_DELIVERIES) {
            return;
        }
        foreach (array_slice($all, self::MAX_DELIVERIES) as $old) {
            if (($old['status'] ?? '') !== 'pending') {
                $this->store->delete((string) $old['id']);
            }
        }
    }

    /** @return array<string, mixed> */
    private function boundPayload(array $payload): array
    {
        $encoded = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($encoded) <= self::MAX_STORED_PAYLOAD_BYTES) {
            return $payload;
        }

        return [
            '_truncated' => true,
            '_preview' => substr($encoded, 0, 4000) . '…',
        ];
    }

    private function author(array $row): ?UserEntity
    {
        $ownerId = (string) ($row['owner_id'] ?? '');
        if ($ownerId === '') {
            return null;
        }
        try {
            return $this->users->ofId(new Id($ownerId));
        } catch (Throwable) {
            return null;
        }
    }

    private function folderAt(string $workspaceId, string $path): ?WorkFolderEntity
    {
        $names = array_values(array_filter(array_map(
            static fn (string $name): string => mb_strtolower(trim($name)),
            explode('/', $path),
        )));
        $last = array_pop($names);
        if ($last === null) {
            return null;
        }
        $found = $this->folders->filterByWorkspace(new Id($workspaceId))->filterNotTrashed()->search($last);
        foreach ($found as $folder) {
            $above = array_map(
                static fn (WorkFolderEntity $one): string => mb_strtolower(trim($one->getName())),
                $folder->getAncestors(),
            );
            $tail = $names === [] ? [] : array_slice($above, -count($names));
            if (mb_strtolower(trim($folder->getName())) === $last && $tail === $names) {
                return $folder;
            }
        }

        return null;
    }

    private function humanFailureMessage(Throwable $error, string $code): string
    {
        if ($error instanceof ValidationException) {
            return $error->getMessage();
        }
        if ($code === 'insufficient_credits') {
            return __('The workspace does not have enough credits to start this process.');
        }
        if ($code === 'process_folder_not_found') {
            return __('The destination folder configured for this webhook could not be found.');
        }

        return __('The process could not be started from this incoming event.');
    }

    /** @return array<string, mixed> */
    private function deliveryView(array $record): array
    {
        $p = (array) ($record['payload'] ?? []);

        return [
            'id' => (string) $record['id'],
            'process_id' => (string) ($p['process_id'] ?? $record['parent_id'] ?? ''),
            'status' => (string) ($record['status'] ?? ''),
            'source' => (string) ($p['source'] ?? 'http'),
            'received_at' => (int) ($p['received_at'] ?? $record['created_at'] ?? 0),
            'run_id' => isset($p['run_id']) ? (string) $p['run_id'] : null,
            'folder_id' => isset($p['folder_id']) ? (string) $p['folder_id'] : null,
            'folder_name' => isset($p['folder_name']) ? (string) $p['folder_name'] : null,
            'mapped_answers' => is_array($p['mapped_answers'] ?? null) ? $p['mapped_answers'] : [],
            'mapped_by' => is_array($p['mapped_by'] ?? null) ? $p['mapped_by'] : [],
            'missing' => is_array($p['missing'] ?? null) ? $p['missing'] : [],
            'error_code' => isset($p['error_code']) ? (string) $p['error_code'] : null,
            'error_message' => isset($p['error_message']) ? (string) $p['error_message'] : null,
            'raw_payload' => is_array($p['raw_payload'] ?? null) ? $p['raw_payload'] : [],
        ];
    }
}
