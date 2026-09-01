<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use DateTimeImmutable;
use DateTimeInterface;
use Easy\Container\Attributes\Inject;
use Progression\Domain\Entities\CoachGenerationAttemptEntity;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Exceptions\CoachGenerationUnavailableException;
use Progression\Domain\Exceptions\CoachSessionGenerationFailedException;
use Progression\Domain\Repositories\CoachGenerationAttemptRepositoryInterface;
use Progression\Domain\Repositories\CoachSessionRepositoryInterface;
use Progression\Domain\ValueObjects\CoachGenerationReason;
use Progression\Domain\ValueObjects\CoachGenerationTrigger;
use Progression\Domain\ValueObjects\CoachSessionStatus;
use Throwable;

class CoachGenerationService
{
    public function __construct(
        private CoachSessionRepositoryInterface $sessions,
        private CoachGenerationAttemptRepositoryInterface $attempts,
        private LearningSessionGenerator $generator,
        private CoachContextCollector $contextCollector,
        private CoachEvidencePackBuilder $evidencePackBuilder,
        private CoachPublicationPolicy $publicationPolicy,

        #[Inject('option.features.coach.is_enabled')]
        private bool $isCoachFeatureEnabled = true,

        private ?CoachGenerationFailureClassifier $failureClassifier = null
    ) {
    }

    public function generate(
        LearningGoalEntity $goal,
        ?DateTimeInterface $periodStart = null,
        ?DateTimeInterface $periodEnd = null,
        CoachGenerationTrigger $trigger = CoachGenerationTrigger::MANUAL
    ): CoachSessionEntity {
        $periodEnd ??= new DateTimeImmutable();
        $attempt = new CoachGenerationAttemptEntity($goal, $trigger, $periodStart, $periodEnd);
        $this->attempts->add($attempt)->flush();

        try {
            $this->assertAvailable($goal);
        } catch (CoachGenerationUnavailableException $th) {
            $attempt->fail($this->reasonForUnavailable($th));
            $this->attempts->flush();
            throw $th;
        }

        try {
            $context = $this->contextCollector->collect($goal, $periodStart, $periodEnd);
            $attempt->captureContext($context->summary());
            $attempt->recordDiagnosticEvent('context');

            if ($context->sourceCount() === 0) {
                $attempt->recordDiagnosticEvent('context', 1, CoachGenerationReason::INSUFFICIENT_SOURCES->value);
                $attempt->fail(CoachGenerationReason::INSUFFICIENT_SOURCES);
                $this->attempts->flush();

                throw new CoachSessionGenerationFailedException(
                    CoachGenerationReason::INSUFFICIENT_SOURCES,
                    'No eligible coach context source was found.',
                    [
                        'stage' => 'context',
                        'failure_code' => CoachGenerationReason::INSUFFICIENT_SOURCES->value,
                        'source_count' => 0,
                        'evidence_count' => 0,
                    ]
                );
            }

            $evidencePack = $this->evidencePackBuilder->build($context, $goal);
            $attempt
                ->captureEvidencePack($evidencePack->summary())
                ->recordDiagnosticEvent('evidence_pack');

            if ($evidencePack->count() === 0) {
                $attempt->recordDiagnosticEvent('evidence_pack', 1, CoachGenerationReason::INSUFFICIENT_SOURCES->value);
                $attempt->fail(CoachGenerationReason::INSUFFICIENT_SOURCES);
                $this->attempts->flush();

                throw new CoachSessionGenerationFailedException(
                    CoachGenerationReason::INSUFFICIENT_SOURCES,
                    'No usable coach evidence was found.',
                    [
                        'stage' => 'evidence_pack',
                        'failure_code' => CoachGenerationReason::INSUFFICIENT_SOURCES->value,
                        'source_count' => $context->sourceCount(),
                        'evidence_count' => 0,
                    ]
                );
            }

            $attempt->recordDiagnosticEvent('planner');
            $session = $this->generator->generate(
                $goal,
                $periodStart,
                $periodEnd,
                $context->sources(),
                $evidencePack
            );
            $attempt->recordDiagnosticEvent('session');
            $attempt->captureRetries(
                (int) ($session->getContent()['quality_metrics']['planner_retry_count'] ?? 0),
                $this->generator->lastSessionRetryCount()
            );
        } catch (CoachSessionGenerationFailedException $th) {
            $this->closeAttemptForGenerationFailure($attempt, $th->reason(), $th->getMessage());
            $this->attempts->flush();
            throw new CoachSessionGenerationFailedException(
                $th->reason(),
                $th->getMessage(),
                $this->diagnosticsForAttempt($attempt, $th->diagnostics())
            );
        } catch (Throwable $th) {
            $attempt
                ->recordDiagnosticEvent('session', 1, CoachGenerationReason::UNEXPECTED_ERROR->value, $th->getMessage())
                ->fail(CoachGenerationReason::UNEXPECTED_ERROR);
            $this->attempts->flush();
            throw new CoachSessionGenerationFailedException(
                CoachGenerationReason::UNEXPECTED_ERROR,
                $th->getMessage(),
                $this->diagnosticsForAttempt($attempt, [
                    'stage' => 'session',
                    'failure_code' => CoachGenerationReason::UNEXPECTED_ERROR->value,
                ])
            );
        }

        if (!$this->publicationPolicy->isPublishable($session)) {
            $blockedReason = $this->publicationPolicy->blockedReason($session);
            $session->setStatus(CoachSessionStatus::FAILED);
            $attempt
                ->recordQualityRejection('publication_policy', $blockedReason)
                ->recordDiagnosticEvent('quality_check', 2, CoachGenerationReason::QUALITY_REJECTED->value, $blockedReason)
                ->quarantine(CoachGenerationReason::QUALITY_REJECTED);
            $this->attempts->flush();

            throw new CoachSessionGenerationFailedException(
                CoachGenerationReason::QUALITY_REJECTED,
                $blockedReason,
                $this->diagnosticsForAttempt($attempt, [
                    'stage' => 'quality_check',
                    'failure_code' => $this->failureCode($blockedReason, CoachGenerationReason::QUALITY_REJECTED),
                ])
            );
        }

        $attempt->publish($session);
        $attempt->recordDiagnosticEvent('published');
        $this->attempts->flush();

        return $session;
    }

    public function assertAvailable(LearningGoalEntity $goal): void
    {
        if (!$this->isEnabled($goal)) {
            throw new CoachGenerationUnavailableException('coach_disabled');
        }

        if ($this->monthlyBudgetReached($goal)) {
            throw new CoachGenerationUnavailableException('monthly_cost_cap_reached');
        }
    }

    private function isEnabled(LearningGoalEntity $goal): bool
    {
        if (!$this->isCoachFeatureEnabled) {
            return false;
        }

        return $goal->getWorkspace()
            ->getSubscription()
            ?->getPlan()
            ?->getConfig()
            ?->coach
            ?->isEnabled ?? true;
    }

    private function monthlyBudgetReached(LearningGoalEntity $goal): bool
    {
        $cap = $goal->getWorkspace()
            ->getSubscription()
            ?->getPlan()
            ?->getConfig()
            ?->coach
            ?->monthlyCostCap;

        if ($cap === null) {
            return false;
        }

        $monthStart = (new DateTimeImmutable())->modify('first day of this month')->setTime(0, 0, 0);

        return $this->sessions->sumMonthlyCost($goal->getWorkspace(), $monthStart) >= $cap;
    }

    private function reasonForUnavailable(CoachGenerationUnavailableException $th): CoachGenerationReason
    {
        return $th->reason() === 'monthly_cost_cap_reached'
            ? CoachGenerationReason::BUDGET_REACHED
            : CoachGenerationReason::COACH_DISABLED;
    }

    private function closeAttemptForGenerationFailure(
        CoachGenerationAttemptEntity $attempt,
        CoachGenerationReason $reason,
        ?string $message = null
    ): void {
        if ($reason === CoachGenerationReason::QUALITY_REJECTED) {
            $code = $this->failureCode($message, $reason);
            $attempt->recordQualityRejection($code, $message);
            $attempt->recordDiagnosticEvent('quality_check', 2, $code, $message);
            $attempt->quarantine($reason);
            return;
        }

        $attempt->recordDiagnosticEvent(
            $reason === CoachGenerationReason::INSUFFICIENT_SOURCES
                ? ($attempt->getSourceCount() === 0 ? 'context' : 'evidence_pack')
                : 'session',
            2,
            $this->failureCode($message, $reason),
            $message
        );
        $attempt->fail($reason);
    }

    /**
     * @param array<string,mixed> $extra
     * @return array<string,mixed>
     */
    private function diagnosticsForAttempt(CoachGenerationAttemptEntity $attempt, array $extra = []): array
    {
        return array_filter([
            'stage' => $extra['stage'] ?? $attempt->getLastStage(),
            'failure_code' => $extra['failure_code'] ?? $attempt->getQualityRejectionCode() ?? $attempt->getReason()?->value,
            'failure_message' => $extra['failure_message'] ?? $attempt->getQualityRejectionMessage(),
            'source_count' => $attempt->getSourceCount(),
            'source_type_counts' => $attempt->getSourceTypeCounts(),
            'context_status' => $attempt->getContextStatus(),
            'evidence_count' => $attempt->getEvidenceCount(),
            'evidence_type_counts' => $attempt->getEvidenceTypeCounts(),
            'planner_retry_count' => $extra['planner_retry_count'] ?? $attempt->getPlannerRetryCount(),
            'session_retry_count' => $extra['session_retry_count'] ?? $attempt->getSessionRetryCount(),
        ], static fn(mixed $value): bool => $value !== null && $value !== []);
    }

    private function failureCode(?string $message, ?CoachGenerationReason $reason = null): string
    {
        return ($this->failureClassifier ?? new CoachGenerationFailureClassifier())->code($message, $reason);
    }
}
