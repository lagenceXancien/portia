<?php

declare(strict_types=1);

namespace Composio\Application;

use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Composio\Domain\Entities\ComposioConnectionEntity;
use Composio\Domain\Repositories\ComposioConnectionRepositoryInterface;
use Composio\Infrastructure\Http\ComposioTriggers;
use Easy\Container\Attributes\Inject;
use Option\Application\OptionSecretPolicy;
use Presentation\Services\ProcessTemplates;
use Presentation\Services\ProcessWebhookService;
use Presentation\Validation\StandardWebhook;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;
use UnexpectedValueException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Native Composio triggers bound to Portia processes (PR C).
 *
 * Lets a user pick "When a new email arrives in Gmail" or "When a deal is created in HubSpot"
 * directly inside their process without configuring any external webhook URL.
 *
 * Security invariants:
 * - Fail-closed on missing or sentinel `option.composio.webhook_secret` (`503`).
 * - Bounded 1 MiB HTTP body read (`413`) BEFORE signature verification or JSON decoding.
 * - Strict `StandardWebhook` cryptographic verification (`401`).
 * - O(1) lookup of `trigger_id` via `MissionStore` index; dispatches directly into
 *   `ProcessWebhookService::receiveFromTrigger()` (reusing capture, idempotency, AI fallback,
 *   project creation, delivery log, and operational alerts).
 */
final class ComposioTriggerService
{
    public const KIND = 'process_composio_trigger';
    public const INDEX_KIND = 'composio_trigger_index';
    private const GLOBAL_SCOPE = 'composio-global';

    public function __construct(
        private MissionStore $store,
        private ComposioTriggers $triggers,
        private ComposioConnectionRepositoryInterface $connections,
        private ComposioConnectionService $connectionService,
        private ProcessTemplates $templates,
        private ProcessWebhookService $webhooks,
        #[Inject('option.composio.webhook_secret')]
        private ?string $webhookSecret = null,
    ) {
    }

    public function isWebhookConfigured(): bool
    {
        return $this->secret() !== '';
    }

    /**
     * Lists connected apps for this user and their available native triggers.
     *
     * @return array{
     *     configured: bool,
     *     webhook_configured: bool,
     *     apps: list<array{
     *         slug: string,
     *         label: string,
     *         logo: ?string,
     *         connected_account_id: string,
     *         triggers: list<array<string, mixed>>
     *     }>
     * }
     */
    public function availableForUser(UserEntity $user, WorkspaceEntity $workspace): array
    {
        $configured = $this->triggers->isConfigured() && $this->connectionService->isGrantedFor($workspace);
        $webhookConfigured = $this->isWebhookConfigured();
        if (!$configured) {
            return [
                'configured' => false,
                'webhook_configured' => $webhookConfigured,
                'apps' => [],
            ];
        }

        $usable = [];
        foreach ($this->connections->listForUser($workspace->getId(), $user->getId()) as $conn) {
            if ($conn->isUsable() && trim((string) $conn->getConnectedAccountId()) !== '') {
                $usable[$conn->getToolkit()] = $conn;
            }
        }
        if ($usable === []) {
            return [
                'configured' => true,
                'webhook_configured' => $webhookConfigured,
                'apps' => [],
            ];
        }

        $overviewBySlug = [];
        foreach ($this->connectionService->overview($user, $workspace) as $row) {
            $overviewBySlug[$row['slug']] = $row;
        }

        $slugs = array_keys($usable);
        $byToolkit = [];
        try {
            foreach ($this->triggers->listTypes($slugs) as $type) {
                $byToolkit[$type['toolkit']][] = $type;
            }
        } catch (Throwable) {
            // Degrade gracefully if Composio API is momentarily unreachable.
            $byToolkit = [];
        }

        $apps = [];
        foreach ($usable as $slug => $conn) {
            $meta = $overviewBySlug[$slug] ?? null;
            $apps[] = [
                'slug' => $slug,
                'label' => is_array($meta) && trim((string) ($meta['label'] ?? '')) !== ''
                    ? (string) $meta['label']
                    : ucfirst($slug),
                'logo' => is_array($meta) ? ($meta['logo'] ?? null) : null,
                'connected_account_id' => (string) $conn->getConnectedAccountId(),
                'triggers' => $byToolkit[$slug] ?? [],
            ];
        }
        usort($apps, static fn (array $a, array $b): int => strcasecmp($a['label'], $b['label']));

        return [
            'configured' => true,
            'webhook_configured' => $webhookConfigured,
            'apps' => $apps,
        ];
    }

    /** @return null|array<string, mixed> */
    public function getForProcess(string $processId, string $workspaceId): ?array
    {
        $row = $this->store->byKey(self::KIND, $workspaceId, self::bindingKey($processId));
        if ($row === null) {
            return null;
        }

        return $this->view($row);
    }

    /**
     * Binds or updates a native Composio trigger on a published process.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function upsertForProcess(
        string $processId,
        string $workspaceId,
        UserEntity $actor,
        string $toolkit,
        string $triggerSlug,
        string $triggerName = '',
        array $config = [],
        bool $enabled = true,
    ): array {
        $this->templates->get($processId, $workspaceId, true);

        if (!$this->isWebhookConfigured()) {
            throw new ValidationException(
                self::tr('Connected app triggers are not enabled on this platform yet. Ask an administrator to finish the setup.'),
                'trigger_slug',
            );
        }

        $cleanToolkit = strtolower(trim($toolkit));
        $cleanSlug = trim($triggerSlug);
        if ($cleanToolkit === '' || $cleanSlug === '') {
            throw new ValidationException(self::tr('Choose a connected app and an event.'), 'trigger_slug');
        }

        $connection = $this->findUsableConnection($workspaceId, $actor, $cleanToolkit);
        if ($connection === null || trim((string) $connection->getConnectedAccountId()) === '') {
            throw new ValidationException(
                self::tr('Connect this app in Settings before using it as a trigger.'),
                'toolkit',
            );
        }
        $connectedAccountId = (string) $connection->getConnectedAccountId();

        $existing = $this->store->byKey(self::KIND, $workspaceId, self::bindingKey($processId));
        $oldTriggerId = is_array($existing) ? (string) ($existing['payload']['trigger_id'] ?? '') : '';
        $oldSlug = is_array($existing) ? (string) ($existing['payload']['trigger_slug'] ?? '') : '';
        $oldAccount = is_array($existing) ? (string) ($existing['payload']['connected_account_id'] ?? '') : '';

        $upserted = $this->triggers->upsertInstance($cleanSlug, $connectedAccountId, $config);
        $newTriggerId = $upserted['trigger_id'];

        if (!$enabled) {
            $this->triggers->setEnabled($newTriggerId, false);
        }

        if ($oldTriggerId !== '' && $oldTriggerId !== $newTriggerId) {
            $this->deleteRemoteQuietly($oldTriggerId);
            $this->deleteIndex($oldTriggerId);
        } elseif ($oldTriggerId !== '' && ($oldSlug !== $cleanSlug || $oldAccount !== $connectedAccountId)) {
            $this->deleteIndex($oldTriggerId);
        }

        $payload = [
            'process_id' => $processId,
            'workspace_id' => $workspaceId,
            'owner_id' => (string) $actor->getId(),
            'toolkit' => $cleanToolkit,
            'trigger_slug' => $cleanSlug,
            'trigger_name' => trim($triggerName) !== '' ? trim($triggerName) : $cleanSlug,
            'trigger_id' => $newTriggerId,
            'connected_account_id' => $connectedAccountId,
            'config' => $config,
            'updated_at' => time(),
        ];
        $status = $enabled ? 'active' : 'paused';

        if ($existing === null) {
            $row = $this->store->create(
                self::KIND,
                $workspaceId,
                (string) $actor->getId(),
                self::bindingKey($processId),
                $payload,
                $processId,
                $status,
            );
        } else {
            $existing['payload'] = $payload;
            $existing['status'] = $status;
            $row = $this->store->save($existing);
        }

        $this->saveIndex($newTriggerId, $processId, $workspaceId, (string) $row['id'], (string) $actor->getId());

        return $this->view($row);
    }

    /** @return null|array<string, mixed> */
    public function setEnabledForProcess(string $processId, string $workspaceId, bool $enabled): ?array
    {
        $row = $this->store->byKey(self::KIND, $workspaceId, self::bindingKey($processId));
        if ($row === null) {
            return null;
        }

        $triggerId = (string) ($row['payload']['trigger_id'] ?? '');
        if ($triggerId !== '') {
            $this->triggers->setEnabled($triggerId, $enabled);
        }

        $row['status'] = $enabled ? 'active' : 'paused';
        $row['payload']['updated_at'] = time();
        $row = $this->store->save($row);

        return $this->view($row);
    }

    /** Removes the binding locally and deletes the remote Composio trigger instance (best-effort). */
    public function removeForProcess(string $processId, string $workspaceId): void
    {
        $row = $this->store->byKey(self::KIND, $workspaceId, self::bindingKey($processId));
        if ($row === null) {
            return;
        }

        $triggerId = (string) ($row['payload']['trigger_id'] ?? '');
        if ($triggerId !== '') {
            $this->deleteRemoteQuietly($triggerId);
            $this->deleteIndex($triggerId);
        }

        $this->store->delete((string) $row['id']);
    }

    /**
     * Public incoming webhook receiver for `POST /api/webhooks/composio`.
     *
     * @return array{http_status: int, body: array<string, mixed>}
     */
    public function handleWebhook(ServerRequestInterface $request): array
    {
        $rawBody = $this->readBoundedBody($request);
        if ($rawBody === null) {
            return ['http_status' => 413, 'body' => ['code' => 'payload_too_large']];
        }

        $secret = $this->secret();
        if ($secret === '') {
            return ['http_status' => 503, 'body' => ['code' => 'composio_webhook_not_configured']];
        }

        try {
            $decodedObj = (new StandardWebhook($secret))->verify($request, $rawBody);
            $decoded = json_decode((string) json_encode($decodedObj, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        } catch (UnexpectedValueException) {
            return ['http_status' => 401, 'body' => ['code' => 'invalid_signature']];
        } catch (Throwable) {
            return ['http_status' => 400, 'body' => ['code' => 'invalid_payload']];
        }

        if (!is_array($decoded)) {
            return ['http_status' => 400, 'body' => ['code' => 'invalid_payload']];
        }

        $triggerId = $this->extractTriggerId($decoded);
        if ($triggerId === '') {
            return ['http_status' => 200, 'body' => ['status' => 'ignored']];
        }

        $index = $this->store->byKey(self::INDEX_KIND, self::GLOBAL_SCOPE, self::indexKey($triggerId));
        if ($index === null) {
            return ['http_status' => 200, 'body' => ['status' => 'ignored']];
        }

        $processId = (string) ($index['payload']['process_id'] ?? '');
        $workspaceId = (string) ($index['payload']['workspace_id'] ?? '');
        if ($processId === '' || $workspaceId === '') {
            return ['http_status' => 200, 'body' => ['status' => 'ignored']];
        }

        $binding = $this->store->byKey(self::KIND, $workspaceId, self::bindingKey($processId));
        if ($binding === null) {
            $this->deleteIndex($triggerId);
            return ['http_status' => 200, 'body' => ['status' => 'ignored']];
        }

        if ((string) ($binding['status'] ?? '') !== 'active') {
            return ['http_status' => 200, 'body' => ['status' => 'paused']];
        }

        $eventData = is_array($decoded['data'] ?? null)
            ? $decoded['data']
            : (is_array($decoded['payload'] ?? null) ? $decoded['payload'] : $decoded);

        $webhookId = trim($request->getHeaderLine('webhook-id'));
        $idempotencyKey = $webhookId !== '' ? 'composio:' . $webhookId : '';
        $source = (string) ($binding['payload']['trigger_name'] ?? $binding['payload']['toolkit'] ?? 'Composio');

        try {
            return $this->webhooks->receiveFromTrigger(
                $processId,
                $workspaceId,
                $eventData,
                $source,
                $idempotencyKey,
            );
        } catch (MissionException|ValidationException $error) {
            if ($error instanceof ValidationException || $error->httpStatus === 404) {
                $this->deleteIndex($triggerId);
            }
            return ['http_status' => 200, 'body' => ['status' => 'ignored']];
        }
    }

    private function secret(): string
    {
        $val = trim((string) $this->webhookSecret);
        if ($val === '' || $val === OptionSecretPolicy::SENTINEL) {
            return '';
        }

        return $val;
    }

    private function findUsableConnection(string $workspaceId, UserEntity $actor, string $toolkit): ?ComposioConnectionEntity
    {
        foreach ($this->connections->listForUser(new \Shared\Domain\ValueObjects\Id($workspaceId), $actor->getId()) as $conn) {
            if ($conn->getToolkit() === $toolkit && $conn->isUsable()) {
                return $conn;
            }
        }

        return null;
    }

    private function readBoundedBody(ServerRequestInterface $request): ?string
    {
        $stream = $request->getBody();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $limit = ProcessWebhookService::MAX_BODY_BYTES;
        $buf = '';
        while (!$stream->eof()) {
            $chunk = $stream->read(65536);
            if ($chunk === '') {
                break;
            }
            $buf .= $chunk;
            if (strlen($buf) > $limit) {
                return null;
            }
        }

        return $buf;
    }

    /** @param array<string, mixed> $decoded */
    private function extractTriggerId(array $decoded): string
    {
        $candidates = [
            $decoded['metadata']['trigger_id'] ?? null,
            $decoded['metadata']['triggerId'] ?? null,
            $decoded['trigger_id'] ?? null,
            $decoded['triggerId'] ?? null,
            $decoded['payload']['metadata']['trigger_id'] ?? null,
        ];
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return '';
    }

    private function saveIndex(string $triggerId, string $processId, string $workspaceId, string $bindingId, string $ownerId): void
    {
        $key = self::indexKey($triggerId);
        $payload = [
            'trigger_id' => $triggerId,
            'process_id' => $processId,
            'workspace_id' => $workspaceId,
            'binding_id' => $bindingId,
        ];
        $existing = $this->store->byKey(self::INDEX_KIND, self::GLOBAL_SCOPE, $key);
        if ($existing === null) {
            $this->store->create(self::INDEX_KIND, self::GLOBAL_SCOPE, $ownerId, $key, $payload, $processId, 'active');
        } else {
            $existing['payload'] = $payload;
            $existing['status'] = 'active';
            $this->store->save($existing);
        }
    }

    private function deleteIndex(string $triggerId): void
    {
        $existing = $this->store->byKey(self::INDEX_KIND, self::GLOBAL_SCOPE, self::indexKey($triggerId));
        if ($existing !== null) {
            $this->store->delete((string) $existing['id']);
        }
    }

    private function deleteRemoteQuietly(string $triggerId): void
    {
        try {
            $this->triggers->deleteInstance($triggerId);
        } catch (Throwable) {
            // Never block local cleanup if Composio is momentarily unreachable.
        }
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function view(array $row): array
    {
        $p = (array) ($row['payload'] ?? []);

        return [
            'id' => (string) $row['id'],
            'process_id' => (string) ($p['process_id'] ?? ''),
            'toolkit' => (string) ($p['toolkit'] ?? ''),
            'trigger_slug' => (string) ($p['trigger_slug'] ?? ''),
            'trigger_name' => (string) ($p['trigger_name'] ?? ''),
            'trigger_id' => (string) ($p['trigger_id'] ?? ''),
            'connected_account_id' => (string) ($p['connected_account_id'] ?? ''),
            'config' => is_array($p['config'] ?? null) ? $p['config'] : [],
            'status' => (string) ($row['status'] ?? 'active'),
            'updated_at' => (int) ($p['updated_at'] ?? 0),
        ];
    }

    private static function bindingKey(string $processId): string
    {
        return 'composio-trigger:' . $processId;
    }

    private static function indexKey(string $triggerId): string
    {
        return 'trigger:' . $triggerId;
    }

    private static function tr(string $text): string
    {
        return function_exists('__') ? __($text) : $text;
    }
}
