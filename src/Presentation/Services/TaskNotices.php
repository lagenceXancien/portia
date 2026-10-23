<?php

declare(strict_types=1);

namespace Presentation\Services;

use DateTimeInterface;
use Presentation\Security\CanonicalPublicUrl;
use Shared\Infrastructure\Email\EmailService;
use Shared\Infrastructure\I18n\LocaleTranslator;
use Shared\Infrastructure\Notifications\Notifications;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;

/**
 * Tells a task's assignee, in the bell and by e-mail, in their own language (trou n°8):
 * when someone else hands them the task, and when its reminder or due date comes.
 * A failure to send is logged, never the caller's.
 */
class TaskNotices
{
    public function __construct(
        private Notifications $notifications,
        private EmailService $email,
        private CanonicalPublicUrl $urls,
        private LocaleTranslator $locales,
    ) {
    }

    public function assigned(WorkFolderTaskEntity $task, UserEntity $giver): void
    {
        $assignee = $task->getAssignee();
        if ($assignee === null || $assignee->getId()->equals($giver->getId())) {
            return;
        }

        $this->tell($task, $assignee, 'task', fn (): string => __(':name gave you the task “:title”', [
            ':name' => trim($giver->getFirstName()->value . ' ' . $giver->getLastName()->value),
            ':title' => $task->getTitle(),
        ]));
    }

    public function remind(WorkFolderTaskEntity $task): void
    {
        $assignee = $task->getAssignee();
        if ($assignee === null) {
            return;
        }

        $line = fn (): string => __('Reminder: “:title”', [':title' => $task->getTitle()]);
        $this->tell($task, $assignee, 'task_reminder', $line);
    }

    /** @param callable():string $line */
    private function tell(WorkFolderTaskEntity $task, UserEntity $person, string $kind, callable $line): void
    {
        $locale = $person->getLanguage()->value;
        $folder = $task->getFolder();
        $path = '/app/work-folders/' . $folder->getId();
        $text = $this->locales->within($locale, $line);
        $due = $this->locales->within($locale, fn (): ?string => self::due($task->getDueAt()));
        $body = trim($folder->getName() . ($due !== null ? ' · ' . $due : ''));

        $workspaceId = (string) $folder->getWorkspace()->getId();
        $this->notifications->notify((string) $person->getId(), $workspaceId, $kind, $text, $path, $body);

        try {
            $this->email->sendTemplate($person->requireContactEmail()->value, '@emails/task-notice.twig', [
                'locale' => $locale,
                'line' => $text,
                'folder' => $folder->getName(),
                'due' => $due,
                'url' => $this->urls->forPath($path),
            ]);
        } catch (\Throwable $error) {
            error_log('task e-mail: ' . $error->getMessage());
        }
    }

    private static function due(?DateTimeInterface $dueAt): ?string
    {
        return $dueAt === null ? null : __('Due :date', [':date' => $dueAt->format('d/m/Y')]);
    }
}
