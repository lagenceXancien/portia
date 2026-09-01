<?php

declare(strict_types=1);

namespace Progression\Infrastructure;

use Application;
use Cron\Domain\Events\CronEvent;
use Easy\EventDispatcher\Mapper\ArrayMapper;
use Override;
use Progression\Domain\Repositories\ActivityLearningSourceRepositoryInterface;
use Progression\Domain\Repositories\CoachGenerationAttemptRepositoryInterface;
use Progression\Domain\Repositories\CoachSessionFeedbackRepositoryInterface;
use Progression\Domain\Repositories\CoachSessionRepositoryInterface;
use Progression\Domain\Repositories\LearningActivityAttemptRepositoryInterface;
use Progression\Domain\Repositories\LearningActivityRepositoryInterface;
use Progression\Domain\Repositories\LearningGoalRepositoryInterface;
use Progression\Domain\Repositories\LearningMasterySnapshotRepositoryInterface;
use Progression\Domain\Repositories\LearningMemoryCardRepositoryInterface;
use Progression\Infrastructure\Repositories\DoctrineOrm\ActivityLearningSourceRepository;
use Progression\Infrastructure\Repositories\DoctrineOrm\CoachGenerationAttemptRepository;
use Progression\Infrastructure\Repositories\DoctrineOrm\CoachSessionFeedbackRepository;
use Progression\Infrastructure\Repositories\DoctrineOrm\CoachSessionRepository;
use Progression\Infrastructure\Repositories\DoctrineOrm\LearningActivityAttemptRepository;
use Progression\Infrastructure\Repositories\DoctrineOrm\LearningActivityRepository;
use Progression\Infrastructure\Repositories\DoctrineOrm\LearningGoalRepository;
use Progression\Infrastructure\Repositories\DoctrineOrm\LearningMasterySnapshotRepository;
use Progression\Infrastructure\Repositories\DoctrineOrm\LearningMemoryCardRepository;
use Progression\Infrastructure\Listeners\GenerateScheduledCoachSessions;
use Progression\Infrastructure\Listeners\SendDailyCoachNotification;
use Shared\Infrastructure\BootstrapperInterface;

class ProgressionModuleBootstrapper implements BootstrapperInterface
{
    public function __construct(
        private Application $app,
        private ArrayMapper $mapper
    ) {
    }

    #[Override]
    public function bootstrap(): void
    {
        $this->app->set(
            LearningGoalRepositoryInterface::class,
            LearningGoalRepository::class
        );

        $this->app->set(
            CoachSessionRepositoryInterface::class,
            CoachSessionRepository::class
        );

        $this->app->set(
            CoachGenerationAttemptRepositoryInterface::class,
            CoachGenerationAttemptRepository::class
        );

        $this->app->set(
            ActivityLearningSourceRepositoryInterface::class,
            ActivityLearningSourceRepository::class
        );

        $this->app->set(
            CoachSessionFeedbackRepositoryInterface::class,
            CoachSessionFeedbackRepository::class
        );

        $this->app->set(
            LearningActivityRepositoryInterface::class,
            LearningActivityRepository::class
        );

        $this->app->set(
            LearningActivityAttemptRepositoryInterface::class,
            LearningActivityAttemptRepository::class
        );

        $this->app->set(
            LearningMemoryCardRepositoryInterface::class,
            LearningMemoryCardRepository::class
        );

        $this->app->set(
            LearningMasterySnapshotRepositoryInterface::class,
            LearningMasterySnapshotRepository::class
        );

        $this->mapper->addEventListener(
            CronEvent::class,
            GenerateScheduledCoachSessions::class
        );

        $this->mapper->addEventListener(
            CronEvent::class,
            SendDailyCoachNotification::class
        );
    }
}
