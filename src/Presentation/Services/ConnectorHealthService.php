<?php

declare(strict_types=1);

namespace Presentation\Services;

use AgentWork\Infrastructure\Persistence\MissionStore;
use Composio\Application\ComposioRequestException;
use Composio\Application\ComposioTriggerService;
use Composio\Domain\Entities\ComposioConnectionEntity;
use Composio\Domain\Repositories\ComposioConnectionRepositoryInterface;
use Composio\Infrastructure\Http\ComposioAccounts;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\ValueObjects\ConnectionState;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\I18n\LocaleTranslator;
use Throwable;

/**
 * Proactive health monitoring for MCP and Composio connections (PR D).
 *
 * - MCP: reacts to `RefreshConnectorTools` sync results (raises deduplicated `connector_disconnected`
 *   alert when signed out or after 2+ consecutive sync failures; auto-resolves on healthy sync or OAuth callback).
 * - Composio: probes active connections in bounded batches every 2 hours with exponential backoff on
 *   transient network errors (never false-positives on a 1-shot 5xx); marks explicitly expired/revoked
 *   accounts as `FAILED`, notifies the connection holder (+ workspace owner when an active process trigger
 *   depends on it, naming the impacted processes), and auto-resolves immediately on reconnection.
 */
final class ConnectorHealthService
{
    public const PROBE_KIND = 'connector_health_probe';
    public const PROBE_INTERVAL_SECONDS = 7200; // 2 hours
    private const TRANSIENT_BASE_BACKOFF_SECONDS = 900; // 15 min -> 30m -> 60m -> 120m
    private const MAX_TRANSIENT_BACKOFF_SECONDS = 7200;

    public function __construct(
        private MissionStore $store,
        private OperationalAlerts $alerts,
        private ?ComposioAccounts $composioAccounts = null,
        private ?ComposioConnectionRepositoryInterface $composioConnections = null,
        private ?EntityManagerInterface $entityManager = null,
        private ?LocaleTranslator $locales = null,
    ) {
    }

    /** Called by `RefreshConnectorTools` when an MCP sync fails or requires sign-in. */
    public function onMcpFailure(ConnectionEntity $connection, string $reason = ''): void
    {
        $state = $connection->getState();
        $needsAuth = $state === ConnectionState::NEEDS_AUTH;
        $attempts = $connection->getSyncAttempts()->value;

        // Ignore a single transient failure when the connection is still usable; alert immediately on sign-out or >= 2 failures.
        if (!$needsAuth && $attempts < 2) {
            return;
        }

        $workspace = $connection->getWorkspace();
        $workspaceId = (string) $workspace->getId();
        $connectionId = (string) $connection->getId();
        $holder = $connection->getUser();
        $holderId = (string) $holder->getId();
        $locale = $this->userLocale($holder);
        $name = trim((string) $connection->getConnector()->getName()->value) ?: $this->inLocale($locale, static fn (): string => self::tr('Connected tool'));

        $recipients = [$holderId];
        $ownerId = (string) $workspace->getOwner()->getId();
        if ($ownerId !== '' && $ownerId !== $holderId && $needsAuth) {
            // Notify workspace owner as well when a signed-out connector may impact team workflows.
            $recipients[] = $ownerId;
        }

        // The button's word is written in the reader's language too, like the title (11/12).
        [$title, $summary, $action] = $this->inLocale($locale, static function () use ($name, $needsAuth): array {
            $t = self::tr(':name: reconnection required', [':name' => $name]);
            $s = $needsAuth
                ? self::tr('Sign in again to :name so your Agents and processes can keep using it.', [':name' => $name])
                : self::tr(':name stopped responding after several checks. Open its settings to reconnect or verify it.', [':name' => $name]);
            return [$t, $s, self::tr('Reconnect')];
        });

        $this->alerts->raise(
            $workspaceId,
            OperationalAlerts::CONNECTOR_DISCONNECTED,
            'mcp:' . $connectionId,
            $recipients,
            [
                'title' => $title,
                'summary' => $summary,
                'href' => '/app/settings/connections/' . $connectionId,
                'action_label' => $action,
                'meta' => [
                    'kind' => 'mcp',
                    'connection_id' => $connectionId,
                    'connector_name' => $name,
                    'reason' => mb_substr(trim($reason), 0, 200),
                ],
            ],
        );
    }

    /** Auto-resolves any open MCP disconnection alert after a healthy sync or OAuth reconnection. */
    public function onMcpHealthy(ConnectionEntity $connection): void
    {
        $this->alerts->resolve(
            (string) $connection->getWorkspace()->getId(),
            OperationalAlerts::CONNECTOR_DISCONNECTED,
            'mcp:' . $connection->getId(),
        );
    }

    /** Auto-resolves any open Composio disconnection alert after reconnection or a healthy probe. */
    public function onComposioHealthy(string $workspaceId, string $connectionId): void
    {
        if ($workspaceId === '' || $connectionId === '') {
            return;
        }

        $this->alerts->resolve(
            $workspaceId,
            OperationalAlerts::CONNECTOR_DISCONNECTED,
            'composio:' . $connectionId,
        );
    }

    /**
     * Bounded periodic health check for active Composio connections (called by `CheckConnectorHealth` cron).
     *
     * @return array{checked: int, failed: int, skipped: int}
     */
    public function probeComposioBatch(int $maxConnections = 15, float $timeBudgetSeconds = 35.0): array
    {
        if (
            $this->composioAccounts === null
            || !$this->composioAccounts->isConfigured()
            || $this->composioConnections === null
        ) {
            return ['checked' => 0, 'failed' => 0, 'skipped' => 0];
        }

        $started = microtime(true);
        $checked = 0;
        $failed = 0;
        $skipped = 0;
        $dirtyEm = false;
        $pageSize = 100;
        $offset = 0;

        while ($checked < $maxConnections && (microtime(true) - $started) < $timeBudgetSeconds) {
            $batch = $this->composioConnections->listActive($pageSize, $offset);
            if ($batch === []) {
                break;
            }
            $offset += count($batch);

            foreach ($batch as $connection) {
                if ($checked >= $maxConnections || (microtime(true) - $started) >= $timeBudgetSeconds) {
                    break;
                }

                $accountId = trim((string) $connection->getConnectedAccountId());
                if ($accountId === '') {
                    $skipped++;
                    continue;
                }

                $workspaceId = (string) $connection->getWorkspace()->getId();
                $connectionId = (string) $connection->getId();
                $probe = $this->readProbe($workspaceId, $connectionId);
                $nextCheckAt = (int) ($probe['payload']['next_check_at'] ?? 0);
                if ($nextCheckAt > time()) {
                    $skipped++;
                    continue;
                }

                $checked++;
                if ($this->probeComposio($connection, $accountId)) {
                    $failed++;
                    $dirtyEm = true;
                }
            }

            if (count($batch) < $pageSize) {
                break;
            }
        }

        if ($dirtyEm && $this->entityManager !== null) {
            try {
                $this->entityManager->flush();
            } catch (Throwable) {
                // Alert is already persisted in MissionStore even if ORM flush fails.
            }
        }

        return ['checked' => $checked, 'failed' => $failed, 'skipped' => $skipped];
    }

    /** An account an action was just refused by (29/12): looked at now, whatever its next round. */
    public function probeComposioAccount(string $userId, string $accountId): void
    {
        if ($this->composioAccounts?->isConfigured() !== true) {
            return;
        }
        foreach ($this->composioConnections?->listForSubject(new Id($userId)) ?? [] as $connection) {
            if (
                $connection->isUsable()
                && $connection->getConnectedAccountId() === $accountId
                && $this->probeComposio($connection, $accountId)
            ) {
                $this->entityManager?->flush();
            }
        }
    }

    /** Whether the account no longer opens; a passing trouble only puts its next look off. */
    private function probeComposio(ComposioConnectionEntity $connection, string $accountId): bool
    {
        $workspaceId = (string) $connection->getWorkspace()->getId();
        $connectionId = (string) $connection->getId();
        $holderId = (string) $connection->getUser()->getId();
        try {
            $active = $this->composioAccounts?->read($accountId)['active'] ?? true;
        } catch (Throwable $error) {
            if (
                !$error instanceof ComposioRequestException
                || ($error->statusCode !== 404 && !$error->needsReauthorization())
            ) {
                // Transient network / 5xx / 429 error: exponential backoff, never false-positive!
                $probe = $this->readProbe($workspaceId, $connectionId);
                $transientCount = ((int) ($probe['payload']['transient_failures'] ?? 0)) + 1;
                $backoff = min(
                    self::MAX_TRANSIENT_BACKOFF_SECONDS,
                    self::TRANSIENT_BASE_BACKOFF_SECONDS * (2 ** min($transientCount - 1, 3)),
                );
                $next = time() + $backoff;
                $this->saveProbe($workspaceId, $connectionId, $holderId, $next, $transientCount, 'transient_error');

                return false;
            }
            $active = false;
        }
        if ($active) {
            $this->onComposioHealthy($workspaceId, $connectionId);
        }
        if (!$active) {
            $this->handleComposioExpired($connection);
        }
        $outcome = $active ? 'healthy' : 'expired';
        $this->saveProbe($workspaceId, $connectionId, $holderId, time() + self::PROBE_INTERVAL_SECONDS, 0, $outcome);

        return !$active;
    }

    private function handleComposioExpired(ComposioConnectionEntity $connection): void
    {
        $connection->fail();

        $workspace = $connection->getWorkspace();
        $workspaceId = (string) $workspace->getId();
        $connectionId = (string) $connection->getId();
        $holder = $connection->getUser();
        $holderId = (string) $holder->getId();
        $locale = $this->userLocale($holder);
        $ownerId = (string) $workspace->getOwner()->getId();
        $toolkit = $connection->getToolkit();
        $label = ucfirst(str_replace(['_', '-'], ' ', $toolkit));
        $accountId = (string) ($connection->getConnectedAccountId() ?? '');

        $impacted = $this->findImpactedProcesses($workspaceId, $toolkit, $accountId);
        $recipients = [$holderId];
        if ($impacted !== [] && $ownerId !== '' && $ownerId !== $holderId) {
            $recipients[] = $ownerId;
        }

        [$title, $summary, $action] = $this->inLocale($locale, static function () use ($label, $impacted): array {
            $t = self::tr(':name: reconnection required', [':name' => $label]);
            $s = $impacted !== []
                ? self::tr('Your :name connection expired. Affected processes: :processes.', [
                    ':name' => $label,
                    ':processes' => implode(', ', $impacted),
                ])
                : self::tr('Your :name connection expired. Reconnect it so your Agents and automations can keep using it.', [
                    ':name' => $label,
                ]);
            return [$t, $s, self::tr('Reconnect')];
        });

        $this->alerts->raise(
            $workspaceId,
            OperationalAlerts::CONNECTOR_DISCONNECTED,
            'composio:' . $connectionId,
            $recipients,
            [
                'title' => $title,
                'summary' => $summary,
                'href' => '/app/settings/connections',
                'action_label' => $action,
                'meta' => [
                    'kind' => 'composio',
                    'connection_id' => $connectionId,
                    'toolkit' => $toolkit,
                    'connector_name' => $label,
                    'impacted_processes' => $impacted,
                ],
            ],
        );
    }

    /** @return list<string> */
    private function findImpactedProcesses(string $workspaceId, string $toolkit, string $accountId): array
    {
        $names = [];
        try {
            $bindings = $this->store->list(ComposioTriggerService::KIND, $workspaceId, null, 200);
        } catch (Throwable) {
            return [];
        }

        foreach ($bindings as $binding) {
            if (($binding['status'] ?? '') !== 'active') {
                continue;
            }
            $p = (array) ($binding['payload'] ?? []);
            $bindingAccountId = trim((string) ($p['connected_account_id'] ?? ''));
            if ($bindingAccountId !== '' && $accountId !== '') {
                // Multi-user safety: when both sides know their connected_account_id, match strictly on account ID.
                if ($bindingAccountId !== $accountId) {
                    continue;
                }
            } elseif ((string) ($p['toolkit'] ?? '') !== $toolkit) {
                continue;
            }
            $processId = (string) ($p['process_id'] ?? $binding['parent_id'] ?? '');
            if ($processId === '') {
                continue;
            }
            try {
                $proc = $this->store->get($processId, $workspaceId);
                $procName = trim((string) ($proc['payload']['name'] ?? ''));
                if ($procName !== '' && !in_array($procName, $names, true)) {
                    $names[] = $procName;
                }
            } catch (Throwable) {
                // Ignore deleted process.
            }
        }

        return $names;
    }

    /** @return null|array<string, mixed> */
    private function readProbe(string $workspaceId, string $connectionId): ?array
    {
        return $this->store->byKey(self::PROBE_KIND, $workspaceId, 'composio:' . $connectionId);
    }

    private function saveProbe(
        string $workspaceId,
        string $connectionId,
        string $ownerId,
        int $nextCheckAt,
        int $transientFailures,
        string $state,
    ): void {
        $key = 'composio:' . $connectionId;
        $payload = [
            'connection_id' => $connectionId,
            'last_checked_at' => time(),
            'next_check_at' => $nextCheckAt,
            'transient_failures' => $transientFailures,
            'state' => $state,
        ];
        $existing = $this->readProbe($workspaceId, $connectionId);
        if ($existing === null) {
            $this->store->create(self::PROBE_KIND, $workspaceId, $ownerId, $key, $payload, $connectionId, $state);
        } else {
            $existing['payload'] = $payload;
            $existing['status'] = $state;
            $this->store->save($existing);
        }
    }

    private function userLocale(object $user): string
    {
        try {
            if (method_exists($user, 'getLanguage')) {
                $lang = $user->getLanguage();
                $val = is_object($lang) && property_exists($lang, 'value') ? (string) $lang->value : (string) $lang;
                if (trim($val) !== '') {
                    return trim($val);
                }
            }
        } catch (Throwable) {
            // Fallback to default locale.
        }

        return 'fr-FR';
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function inLocale(string $locale, callable $callback): mixed
    {
        if ($this->locales !== null && $locale !== '') {
            return $this->locales->within($locale, $callback);
        }

        return $callback();
    }

    /** @param array<string, string> $vars */
    private static function tr(string $text, array $vars = []): string
    {
        $translated = function_exists('__') ? __($text) : $text;
        return $vars === [] ? $translated : strtr($translated, $vars);
    }
}
