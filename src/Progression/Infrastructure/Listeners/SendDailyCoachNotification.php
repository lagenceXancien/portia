<?php

declare(strict_types=1);

namespace Progression\Infrastructure\Listeners;

use Cron\Domain\Events\CronEvent;
use DateTime;
use DateTimeImmutable;
use Progression\Application\Services\CoachPublicationPolicy;
use Progression\Application\Services\CoachingScheduleService;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Repositories\CoachSessionRepositoryInterface;
use Progression\Domain\Repositories\LearningGoalRepositoryInterface;
use Progression\Domain\ValueObjects\CoachSessionStatus;
use Progression\Domain\ValueObjects\GoalStatus;
use Psr\Log\LoggerInterface;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use Shared\Infrastructure\Email\EmailService;
use Throwable;

class SendDailyCoachNotification
{
    private const MAX_GOALS_PER_RUN = 25;
    private const MIN_RELEVANCE = 40;

    public function __construct(
        private LearningGoalRepositoryInterface $goals,
        private CoachSessionRepositoryInterface $sessions,
        private CoachingScheduleService $schedule,
        private CoachPublicationPolicy $publicationPolicy,
        private EmailService $email,
        private ?LoggerInterface $logger = null
    ) {
    }

    public function __invoke(CronEvent $event): void
    {
        $now = new DateTimeImmutable();
        $goals = $this->goals
            ->filterByStatus(GoalStatus::ACTIVE)
            ->sortByCreated(SortDirection::ASC)
            ->setMaxResults(new MaxResults(self::MAX_GOALS_PER_RUN));

        foreach ($goals as $goal) {
            /** @var LearningGoalEntity $goal */
            if (!$goal->isNotificationsEnabled()
                || !$this->schedule->isDue($goal, $now)
                || $this->alreadyNotifiedToday($goal, $now)
            ) {
                continue;
            }

            $session = null;
            foreach ($this->sessions
                ->filterByGoal($goal)
                ->filterByStatus(CoachSessionStatus::READY)
                ->filterByMinRelevance(self::MIN_RELEVANCE)
                ->sortByGenerated(SortDirection::DESC)
                ->slice(0, 5) as $candidate) {
                if (!$this->publicationPolicy->isPublishable($candidate, self::MIN_RELEVANCE)) {
                    continue;
                }

                $session = $candidate;
                break;
            }

            if ($session === null) {
                continue;
            }

            try {
                $content = $session->getContent();
                $sourceCount = $content['source_count'] ?? count($content['source_snippets'] ?? []);
                $continuityMessage = $sourceCount > 0
                    ? sprintf(
                        'Ta séance s\'appuie sur %d source%s récente%s.',
                        $sourceCount,
                        $sourceCount > 1 ? 's' : '',
                        $sourceCount > 1 ? 's' : ''
                    )
                    : 'Ta prochaine séance est prête.';

                $this->email->sendTemplate(
                    $goal->getUser()->getEmail()->value,
                    '@emails/coach-daily.twig',
                    [
                        'user' => $goal->getUser(),
                        'goal_title' => $goal->getTitle(),
                        'session_title' => $session->getTitle(),
                        'continuity_message' => $continuityMessage,
                    ]
                );

                $goal->setLastNotifiedAt(new DateTime());
                $this->goals->flush();
            } catch (Throwable $th) {
                $this->logger?->warning('Daily coach notification failed.', [
                    'goal_id' => (string) $goal->getId(),
                    'error' => $th->getMessage(),
                ]);
            }
        }
    }

    private function alreadyNotifiedToday(LearningGoalEntity $goal, DateTimeImmutable $now): bool
    {
        $lastNotified = $goal->getLastNotifiedAt();
        if ($lastNotified === null) {
            return false;
        }

        $todayStart = $this->schedule->generatedWindowStart($now);
        return DateTimeImmutable::createFromMutable($lastNotified) >= $todayStart;
    }
}
