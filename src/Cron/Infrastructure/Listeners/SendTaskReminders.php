<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use Cron\Domain\Events\CronEvent;
use DateTime;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Presentation\Services\TaskNotices;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus;

/**
 * Reminds a task's assignee once (trou n°8): when its reminder comes, or, with no reminder set,
 * the day before its due date. A reminder over a day late or a date already past is skipped,
 * so a backlog never floods anyone.
 */
final class SendTaskReminders
{
    private const BATCH = 100;

    public function __construct(
        private EntityManagerInterface $em,
        private TaskNotices $notices,
    ) {
    }

    public function __invoke(CronEvent $event): void
    {
        $now = new DateTime();
        foreach (self::due($this->em, $now) as $task) {
            try {
                $task->markReminderSent($now);
                $this->notices->remind($task);
            } catch (\Throwable $error) {
                // One task's reminder must never stop the cron's other work.
                error_log('task reminder: ' . $error->getMessage());
            }
        }
        $this->em->flush();
    }

    /** @return list<WorkFolderTaskEntity> the open, assigned tasks whose reminder is due now and not yet sent */
    public static function due(EntityManagerInterface $em, DateTimeInterface $now): array
    {
        $at = DateTime::createFromInterface($now);

        return $em->createQueryBuilder()
            ->select('t')
            ->from(WorkFolderTaskEntity::class, 't')
            ->join('t.folder', 'f')
            ->where('t.assignee IS NOT NULL')
            ->andWhere('f.deletedAt IS NULL')
            ->andWhere('t.reminderSentAt IS NULL')
            ->andWhere('t.status NOT IN (:closed)')
            ->andWhere('(t.remindAt IS NOT NULL AND t.remindAt <= :now AND t.remindAt > :dayAgo)'
                . ' OR (t.remindAt IS NULL AND t.dueAt IS NOT NULL AND t.dueAt <= :dayAhead AND t.dueAt > :now)')
            ->setParameter('closed', [WorkFolderTaskStatus::DONE->value, WorkFolderTaskStatus::CANCELLED->value])
            ->setParameter('now', $at)
            ->setParameter('dayAgo', (clone $at)->modify('-1 day'))
            ->setParameter('dayAhead', (clone $at)->modify('+1 day'))
            ->setMaxResults(self::BATCH)
            ->getQuery()
            ->getResult();
    }
}
