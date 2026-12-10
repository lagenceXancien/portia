<?php

declare(strict_types=1);

namespace Presentation\Services;

use AgentWork\Infrastructure\Persistence\MissionStore;
use Presentation\Security\CanonicalPublicUrl;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Email\EmailService;
use Shared\Infrastructure\I18n\LocaleTranslator;
use Shared\Infrastructure\Notifications\Notifications;
use Throwable;
use User\Domain\Repositories\UserRepositoryInterface;

/**
 * Shared actionable operational alerts for a workspace (PR A webhooks, PR D connectors, PR E credits).
 *
 * Stored in `agent_work_record` (`kind = 'operational_alert'`) with deterministic `dedup_key = "{type}:{subjectId}"`
 * so cron probes and retries never spam recipients. Auto-resolves cleanly when the underlying issue clears
 * (successful replay, connector reconnected, or credits topped up).
 */
final class OperationalAlerts
{
    public const KIND = 'operational_alert';
    public const WEBHOOK_FAILED = 'webhook_failed';
    public const CONNECTOR_DISCONNECTED = 'connector_disconnected';
    public const CREDITS_LOW = 'credits_low';

    public function __construct(
        private MissionStore $store,
        private ?Notifications $notifications = null,
        private ?UserRepositoryInterface $users = null,
        private ?EmailService $email = null,
        private ?CanonicalPublicUrl $urls = null,
        private ?LocaleTranslator $locales = null,
    ) {
    }

    /**
     * Raises or updates an actionable operational alert.
     *
     * Sends 1 bell notification + 1 e-mail per recipient ONLY on transition into `open` (or when `$renotify = true`).
     *
     * @param list<string> $recipientIds
     * @param array{
     *     title: string,
     *     summary?: string,
     *     href?: string,
     *     action_label?: string,
     *     meta?: array<string, mixed>,
     * } $payload
     * @return array<string, mixed>
     */
    public function raise(
        string $workspaceId,
        string $type,
        string $subjectId,
        array $recipientIds,
        array $payload,
        bool $renotify = false,
    ): array {
        $recipients = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): string => is_scalar($id) ? trim((string) $id) : '', $recipientIds),
            static fn (string $id): bool => $id !== '',
        )));
        if ($recipients === []) {
            return [];
        }

        $key = $this->dedupKey($type, $subjectId);
        $existing = $this->store->byKey(self::KIND, $workspaceId, $key);
        $wasOpen = $existing !== null && ($existing['status'] ?? '') === 'open';
        $data = [
            'type' => $type,
            'subject_id' => $subjectId,
            'recipient_ids' => $recipients,
            'title' => mb_substr(trim((string) ($payload['title'] ?? '')), 0, 240),
            'summary' => mb_substr(trim((string) ($payload['summary'] ?? '')), 0, 500),
            'href' => (string) ($payload['href'] ?? '/app/tasks'),
            'action_label' => (string) ($payload['action_label'] ?? ''),
            'meta' => is_array($payload['meta'] ?? null) ? $payload['meta'] : [],
            'raised_at' => $wasOpen ? (int) ($existing['payload']['raised_at'] ?? time()) : time(),
        ];

        if ($existing === null) {
            $record = $this->store->create(self::KIND, $workspaceId, $recipients[0], $key, $data, null, 'open');
        } else {
            $existing['payload'] = $data;
            $existing['status'] = 'open';
            $record = $this->store->save($existing);
        }

        if (!$wasOpen || $renotify) {
            $this->dispatchNotices($workspaceId, $recipients, $data);
        }

        return $this->view($record);
    }

    /** Marks an open alert resolved so it disappears automatically from My tasks. */
    public function resolve(string $workspaceId, string $type, string $subjectId): bool
    {
        $record = $this->store->byKey(self::KIND, $workspaceId, $this->dedupKey($type, $subjectId));
        if ($record === null || ($record['status'] ?? '') !== 'open') {
            return false;
        }
        $record['status'] = 'resolved';
        $record['payload']['resolved_at'] = time();
        $this->store->save($record);

        return true;
    }

    /** Dismisses an open alert for a recipient. Never overwrites an already-resolved alert. */
    public function dismiss(string $alertId, string $workspaceId, string $userId): ?array
    {
        try {
            $record = $this->store->get($alertId, $workspaceId);
        } catch (Throwable) {
            return null;
        }
        if ($record['kind'] !== self::KIND || ($record['status'] ?? '') !== 'open') {
            return null;
        }
        if (!$this->isRecipient($record, $userId)) {
            return null;
        }
        $record['status'] = 'dismissed';
        $record['payload']['dismissed_at'] = time();
        $record['payload']['dismissed_by'] = $userId;
        $record = $this->store->save($record);

        return $this->view($record);
    }

    /**
     * Open operational alerts targeting `$userId` in `$workspaceId`, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function openForUser(string $workspaceId, string $userId): array
    {
        $rows = [];
        foreach ($this->store->listByStatuses(self::KIND, $workspaceId, ['open'], 200) as $record) {
            if (!$this->isRecipient($record, $userId)) {
                continue;
            }
            $rows[] = $this->view($record);
        }

        return $rows;
    }

    private function isRecipient(array $record, string $userId): bool
    {
        $recipients = (array) ($record['payload']['recipient_ids'] ?? []);
        if ($recipients !== []) {
            return in_array($userId, $recipients, true);
        }

        return ($record['owner_id'] ?? '') === $userId;
    }

    /** @return array<string, mixed> */
    private function view(array $record): array
    {
        $p = (array) ($record['payload'] ?? []);

        return [
            'id' => (string) $record['id'],
            'type' => (string) ($p['type'] ?? ''),
            'subject_id' => (string) ($p['subject_id'] ?? ''),
            'status' => (string) ($record['status'] ?? 'open'),
            'title' => (string) ($p['title'] ?? ''),
            'summary' => (string) ($p['summary'] ?? ''),
            'href' => (string) ($p['href'] ?? '/app/tasks'),
            'action_label' => (string) ($p['action_label'] ?? ''),
            'meta' => is_array($p['meta'] ?? null) ? $p['meta'] : [],
            'created_at' => (int) ($record['created_at'] ?? 0),
            'updated_at' => (int) ($record['updated_at'] ?? 0),
        ];
    }

    /**
     * @param list<string> $recipientIds
     * @param array<string, mixed> $data
     */
    private function dispatchNotices(string $workspaceId, array $recipientIds, array $data): void
    {
        $title = (string) ($data['title'] ?? '');
        $summary = (string) ($data['summary'] ?? '');
        $href = (string) ($data['href'] ?? '/app/tasks');
        $kind = (string) ($data['type'] ?? 'alert');
        $actionLabel = (string) ($data['action_label'] ?? '');

        foreach ($recipientIds as $recipientId) {
            $this->notifications?->notify($recipientId, $workspaceId, $kind, $title, $href, $summary !== '' ? $summary : null);

            if ($this->users === null || $this->email === null || $this->urls === null) {
                continue;
            }
            try {
                $person = $this->users->ofId(new Id($recipientId));
                $locale = $person->getLanguage()->value;
                $send = fn () => $this->email->sendTemplate($person->requireContactEmail()->value, '@emails/operational-alert.twig', [
                    'locale' => $locale,
                    'line' => $title,
                    'summary' => $summary,
                    'action_label' => $actionLabel !== '' ? $actionLabel : self::tr('Open in Avatawork'),
                    'url' => $this->urls->forPath($href),
                ]);
                if ($this->locales !== null) {
                    $this->locales->within($locale, $send);
                } else {
                    $send();
                }
            } catch (Throwable $error) {
                error_log('operational alert e-mail: ' . $error->getMessage());
            }
        }
    }

    private static function tr(string $text): string
    {
        return function_exists('__') ? __($text) : $text;
    }

    private function dedupKey(string $type, string $subjectId): string
    {
        return $type . ':' . $subjectId;
    }
}
