<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningActivityAttemptEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Repositories\CoachSessionRepositoryInterface;
use Progression\Domain\Repositories\LearningActivityAttemptRepositoryInterface;
use Progression\Domain\Repositories\LearningActivityRepositoryInterface;
use Progression\Domain\ValueObjects\CoachSessionStatus;
use Progression\Domain\ValueObjects\LearningActivityStatus;

class LearningAnalyticsService
{
    public function __construct(
        private CoachSessionRepositoryInterface $sessions,
        private LearningActivityRepositoryInterface $activities,
        private LearningActivityAttemptRepositoryInterface $attempts
    ) {
    }

    /**
     * @return array<string,mixed>
     */
    public function summarizeGoal(LearningGoalEntity $goal): array
    {
        $sessionStats = $this->sessionStats($goal);
        $activityStats = $this->activityStats($goal);
        $attemptStats = $this->attemptStats($goal);

        return [
            'goal_id' => (string) $goal->getId(),
            'session_count' => $sessionStats['total'],
            'learning_session_v2_count' => $sessionStats['v2'],
            'ai_session_count' => $sessionStats['ai'],
            'fallback_session_count' => $sessionStats['fallback'],
            'ai_planner_session_count' => $sessionStats['planner_ai'],
            'fallback_planner_session_count' => $sessionStats['planner_fallback'],
            'degraded_planner_session_count' => $sessionStats['planner_degraded'],
            'planner_fallback_reasons' => $sessionStats['planner_fallback_reasons'],
            'quality_rejected_session_count' => $sessionStats['quality_rejected'],
            'session_completion_rate' => $this->rate($sessionStats['completed'], $sessionStats['total']),
            'activity_count' => $activityStats['total'],
            'completed_activity_count' => $activityStats['completed'],
            'review_activity_count' => $activityStats['review'],
            'ignored_activity_count' => $activityStats['ignored'],
            'archived_activity_count' => $activityStats['archived'],
            'remediation_activity_count' => $activityStats['remediation'],
            'retry_activity_count' => $activityStats['retry'],
            'ai_generated_adaptive_activity_count' => $activityStats['ai_adaptive'],
            'fallback_generated_adaptive_activity_count' => $activityStats['fallback_adaptive'],
            'activity_completion_rate' => $this->rate($activityStats['completed'], $activityStats['total']),
            'attempt_count' => $attemptStats['total'],
            'ai_evaluation_count' => $attemptStats['ai'],
            'fallback_evaluation_count' => $attemptStats['fallback'],
            'quality_rejected_evaluation_count' => $attemptStats['quality_rejected'],
            'evaluation_ai_rate' => $this->rate($attemptStats['ai'], $attemptStats['total']),
            'evaluation_quality_rejection_rate' => $this->rate($attemptStats['quality_rejected'], $attemptStats['total']),
            'remediation_rate' => $this->rate($activityStats['remediation'], $attemptStats['total']),
            'average_score' => $attemptStats['scored'] > 0
                ? round($attemptStats['score_sum'] / $attemptStats['scored'], 2)
                : null,
            'verdicts' => $attemptStats['verdicts'],
            'activity_statuses' => $activityStats['statuses'],
            'known_ai_cost_total' => $sessionStats['cost_known'] > 0 ? $sessionStats['cost_sum'] : null,
            'known_ai_cost_session_count' => $sessionStats['cost_known'],
            'known_ai_evaluation_cost_total' => $attemptStats['cost_known'] > 0 ? $attemptStats['cost_sum'] : null,
            'known_ai_evaluation_cost_count' => $attemptStats['cost_known'],
            'known_ai_remediation_cost_total' => $activityStats['cost_known'] > 0 ? $activityStats['cost_sum'] : null,
            'known_ai_remediation_cost_count' => $activityStats['cost_known'],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function sessionStats(LearningGoalEntity $goal): array
    {
        $stats = [
            'total' => 0,
            'v2' => 0,
            'ai' => 0,
            'fallback' => 0,
            'planner_ai' => 0,
            'planner_fallback' => 0,
            'planner_degraded' => 0,
            'planner_fallback_reasons' => [],
            'quality_rejected' => 0,
            'completed' => 0,
            'cost_known' => 0,
            'cost_sum' => 0.0,
        ];

        foreach ($this->sessions->filterByGoal($goal) as $session) {
            if (!$session instanceof CoachSessionEntity) {
                continue;
            }

            $content = $session->getContent();
            $stats['total']++;
            $stats['v2'] += $session->getSessionType() === LearningSessionContractValidator::SCHEMA_VERSION ? 1 : 0;
            $stats['completed'] += $session->getStatus() === CoachSessionStatus::COMPLETED ? 1 : 0;

            if (($content['content_source'] ?? null) === 'ai') {
                $stats['ai']++;
            }

            if (($content['content_source'] ?? null) === 'fallback') {
                $stats['fallback']++;
            }

            $plannerSource = (string) ($content['quality_metrics']['planner_source'] ?? '');
            if ($plannerSource === 'ai') {
                $stats['planner_ai']++;
            }

            if ($plannerSource === 'fallback') {
                $stats['planner_fallback']++;
            }

            if (($content['quality_metrics']['planner_quality_status'] ?? null) === 'degraded_fallback') {
                $stats['planner_degraded']++;
            }

            $plannerFallbackReason = (string) (
                $content['quality_metrics']['planner_fallback_reason']
                ?? $content['prompt_payload']['plan_fallback_reason']
                ?? ''
            );
            if ($plannerFallbackReason !== '') {
                $stats['planner_fallback_reasons'][$plannerFallbackReason] = (
                    $stats['planner_fallback_reasons'][$plannerFallbackReason] ?? 0
                ) + 1;
            }

            if (($content['quality_metrics']['fallback_reason'] ?? null) === 'quality_gate_rejected') {
                $stats['quality_rejected']++;
            }

            $cost = $this->knownCost($content);

            if ($cost !== null) {
                $stats['cost_known']++;
                $stats['cost_sum'] += $cost;
            }
        }

        return $stats;
    }

    /**
     * @return array<string,mixed>
     */
    private function activityStats(LearningGoalEntity $goal): array
    {
        $statuses = [];
        $stats = [
            'total' => 0,
            'completed' => 0,
            'review' => 0,
            'ignored' => 0,
            'archived' => 0,
            'remediation' => 0,
            'retry' => 0,
            'ai_adaptive' => 0,
            'fallback_adaptive' => 0,
            'cost_known' => 0,
            'cost_sum' => 0.0,
        ];

        foreach ($this->activities->filterByGoal($goal) as $activity) {
            if (!$activity instanceof LearningActivityEntity) {
                continue;
            }

            $status = $activity->getStatus()->value;
            $rubric = $activity->getHiddenRubric();
            $stats['total']++;
            $statuses[$status] = ($statuses[$status] ?? 0) + 1;
            $stats['completed'] += $activity->getStatus() === LearningActivityStatus::COMPLETED ? 1 : 0;
            $stats['review'] += $activity->getStatus() === LearningActivityStatus::NEEDS_REVIEW ? 1 : 0;
            $stats['ignored'] += $activity->getStatus() === LearningActivityStatus::IGNORED ? 1 : 0;
            $stats['archived'] += $activity->getStatus() === LearningActivityStatus::ARCHIVED ? 1 : 0;

            if (isset($rubric['source_attempt_id'])) {
                $stats['remediation']++;
            }

            if (isset($rubric['retry_from_attempt_id']) || isset($rubric['retry_requested_from_activity_id'])) {
                $stats['retry']++;
            }

            if (
                isset($rubric['source_attempt_id'])
                || isset($rubric['retry_from_attempt_id'])
                || isset($rubric['retry_requested_from_activity_id'])
            ) {
                $stats['ai_adaptive'] += ($rubric['remediation_content_source'] ?? null) === 'ai' ? 1 : 0;
                $stats['fallback_adaptive'] += ($rubric['remediation_content_source'] ?? null) === 'fallback' ? 1 : 0;
            }

            $cost = $this->knownCost($rubric, 'remediation_ai_cost');

            if ($cost !== null) {
                $stats['cost_known']++;
                $stats['cost_sum'] += $cost;
            }
        }

        return $stats + ['statuses' => $statuses];
    }

    /**
     * @return array<string,mixed>
     */
    private function attemptStats(LearningGoalEntity $goal): array
    {
        $verdicts = [];
        $stats = [
            'total' => 0,
            'ai' => 0,
            'fallback' => 0,
            'quality_rejected' => 0,
            'scored' => 0,
            'score_sum' => 0,
            'cost_known' => 0,
            'cost_sum' => 0.0,
        ];

        foreach ($this->attempts->filterByGoal($goal) as $attempt) {
            if (!$attempt instanceof LearningActivityAttemptEntity) {
                continue;
            }

            $evaluation = $attempt->getEvaluationJson();
            $source = (string) ($evaluation['evaluation_source'] ?? '');
            $isValidatedAi = $source === 'ai' && ($evaluation['quality_status'] ?? null) === 'ai_validated';
            $stats['total']++;
            $stats['ai'] += $source === 'ai' ? 1 : 0;
            $stats['fallback'] += $source === 'fallback' ? 1 : 0;
            $stats['quality_rejected'] += ($evaluation['fallback_reason'] ?? null) === 'quality_gate_rejected' ? 1 : 0;

            if ($isValidatedAi) {
                $verdict = $attempt->getVerdict()?->value ?? (string) ($evaluation['verdict'] ?? 'unknown');
                $verdicts[$verdict] = ($verdicts[$verdict] ?? 0) + 1;
            }

            if ($isValidatedAi && $attempt->getScore() !== null) {
                $stats['scored']++;
                $stats['score_sum'] += $attempt->getScore();
            }

            $cost = $this->knownCost($evaluation);

            if ($cost !== null) {
                $stats['cost_known']++;
                $stats['cost_sum'] += $cost;
            }
        }

        return $stats + ['verdicts' => $verdicts];
    }

    /**
     * @param array<string,mixed> $content
     */
    private function knownCost(array $content, ?string $preferredKey = null): ?float
    {
        $cost = ($preferredKey !== null ? ($content[$preferredKey] ?? null) : null)
            ?? $content['quality_metrics']['total_ai_cost']
            ?? $content['quality_metrics']['cost']
            ?? $content['quality_metrics']['ai_cost']
            ?? $content['cost']
            ?? $content['ai_cost']
            ?? null;

        return is_numeric($cost) ? (float) $cost : null;
    }

    private function rate(int $part, int $total): ?float
    {
        return $total > 0 ? round($part / $total, 4) : null;
    }
}
