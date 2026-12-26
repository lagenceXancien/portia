<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Infrastructure\Chat\WorkflowThread;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Presentation\Security\CanonicalPublicUrl;
use Shared\Infrastructure\Email\EmailService;
use Shared\Infrastructure\I18n\LocaleTranslator;
use Shared\Infrastructure\Notifications\Notifications;
use Throwable;
use User\Domain\Entities\UserEntity;

/** Says each reminder at its hour, in the person's language: the bell, an e-mail, and where it was asked. */
class ReminderNotices
{
    public function __construct(
        private MissionStore $store,
        private MissionAccess $access,
        private Notifications $bell,
        private EmailService $email,
        private CanonicalPublicUrl $urls,
        private LocaleTranslator $locales,
        private WorkflowThread $threads,
    ) {
    }

    public function dispatch(): void
    {
        foreach ($this->store->due(AgentReminders::KIND, 100) as $row) {
            $lease = $this->store->claim($row['id'], 120);
            if ($lease === null) {
                continue;
            }
            try {
                $this->ring($row);
            } catch (Throwable $error) {
                error_log('reminder ' . $row['id'] . ': ' . $error->getMessage());
            } finally {
                $this->store->release($row['id'], $lease);
            }
        }
    }

    private function ring(array $row): void
    {
        try {
            [, $person] = $this->access->identities($row);
        } catch (Throwable) {
            // They left the workspace: nobody to remind.
            $row['status'] = 'cancelled';
            $this->store->save($row);

            return;
        }
        // Moved on before it is said: a channel that fails must not ring the others again every minute.
        $next = AgentReminders::following($row);
        $row['status'] = $next === null ? 'done' : 'pending';
        $row['next_at'] = $next ?? $row['next_at'];
        $this->store->save($row);

        $conversation = $this->conversation($row, $person);
        $path = $conversation === null ? '/app/routines' : '/app/chat/' . $conversation;
        $line = $this->within($person, 'Reminder: “:title”', [':title' => $row['payload']['text']]);
        $this->tell('bell', fn () => $this->bell->notify(
            (string) $person->getId(),
            $row['workspace_id'],
            'task_reminder',
            $line,
            $path,
        ));
        $this->tell('thread', fn () => $conversation === null ? null : $this->threads->note(
            $conversation,
            '⏰ ' . $line,
            speaker: isset($row['payload']['agent']) ? ['name' => $row['payload']['agent'], 'role' => 'agent'] : null,
        ));
        $this->tell('e-mail', fn () => $this->email->sendTemplate(
            $person->requireContactEmail()->value,
            '@emails/task-notice.twig',
            [
                'locale' => $person->getLanguage()->value, 'line' => $line, 'folder' => '', 'due' => null,
                'url' => $this->urls->forPath($path), 'button' => $this->within($person, 'Open'),
            ],
        ));
    }

    private function conversation(array $row, UserEntity $person): ?string
    {
        $id = $row['payload']['conversation_id'] ?? null;

        return is_string($id) && $this->threads->isOf($id, $person) ? $id : null;
    }

    /** @param array<string,string> $values */
    private function within(UserEntity $person, string $words, array $values = []): string
    {
        $said = static fn (): string => __($words, $values);

        return (string) $this->locales->within($person->getLanguage()->value, $said);
    }

    private function tell(string $channel, callable $send): void
    {
        try {
            $send();
        } catch (Throwable $error) {
            error_log('reminder ' . $channel . ': ' . $error->getMessage());
        }
    }
}
