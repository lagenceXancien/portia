<?php

declare(strict_types=1);

namespace Progression\Infrastructure\Listeners;

use Cron\Domain\Events\CronEvent;
use DateTimeImmutable;
use Progression\Application\Services\CoachGenerationService;
use Progression\Application\Services\CoachPublicationPolicy;
use Progression\Application\Services\CoachingScheduleService;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Exceptions\CoachGenerationUnavailableException;
use Progression\Domain\Repositories\CoachSessionRepositoryInterface;
use Progression\Domain\Repositories\LearningGoalRepositoryInterface;
use Progression\Domain\ValueObjects\CoachGenerationTrigger;
use Progression\Domain\ValueObjects\GoalStatus;
use Psr\Log\LoggerInterface;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use Throwable;

class GenerateScheduledCoachSessions
{
    private const MAX_GOALS_PER_RUN = 25;
    private const MIN_RELEVANCE = 40;
    private const MAX_DAILY_GENERATIONS = 2;

    public function __construct(
        private LearningGoalRepositoryInterface $goals,
        private CoachSessionRepositoryInterface $sessions,
        private CoachingScheduleService $schedule,
        private CoachGenerationService $generation,
        private CoachPublicationPolicy $publicationPolicy,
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
            if (!$this->schedule->isDue($goal, $now) || $this->alreadyGeneratedToday($goal, $now)) {
                continue;
            }

            try {
                $this->generation->generate(
                    $goal,
                    $this->schedule->sourcePeriodStart($goal, $now),
                    $now,
                    CoachGenerationTrigger::SCHEDULED
                );
            } catch (CoachGenerationUnavailableException $th) {
                $this->logger?->info('Scheduled coach session generation skipped.', [
                    'goal_id' => (string) $goal->getId(),
                    'workspace_id' => (string) $goal->getWorkspace()->getId()->getValue(),
                    'reason' => $th->reason(),
                ]);

                continue;
            } catch (Throwable $th) {
                $this->logger?->warning('Scheduled coach session generation failed.', [
                    'goal_id' => (string) $goal->getId(),
                    'goal_type' => $goal->getGoalType()->value,
                    'error' => $th->getMessage(),
                ]);

                continue;
            }
        }
    }

    private function alreadyGeneratedToday(LearningGoalEntity $goal, DateTimeImmutable $now): bool
    {
        $windowStart = $this->schedule->generatedWindowStart($now);

        $totalToday = $this->sessions
            ->filterByGoal($goal)
            ->generatedBetween($windowStart, $now)
            ->count();

        if ($totalToday === 0) {
            return false;
        }

        if ($totalToday >= self::MAX_DAILY_GENERATIONS) {
            return true;
        }

        foreach ($this->sessions
            ->filterByGoal($goal)
            ->filterByMinRelevance(self::MIN_RELEVANCE)
            ->generatedBetween($windowStart, $now)
            ->sortByGenerated(SortDirection::DESC) as $session) {
            if ($this->publicationPolicy->isPublishable($session, self::MIN_RELEVANCE)) {
                return true;
            }
        }

        return false;
    }
}
