<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use Progression\Domain\Repositories\CoachGenerationAttemptRepositoryInterface;
use Progression\Domain\ValueObjects\CoachGenerationReason;
use Progression\Domain\ValueObjects\CoachGenerationStatus;

final class CoachReadinessMetrics
{
    private const MIN_USABLE_CONTEXT_ATTEMPTS = 20;
    private const MIN_USABLE_CONTEXT_SUCCESS_RATE = 80.0;
    private const MAX_P95_GENERATION_SECONDS = 45;

    public function __construct(
        private CoachGenerationAttemptRepositoryInterface $attempts
    ) {
    }

    /**
     * @return array<string,mixed>
     */
    public function snapshot(int $limit = 200): array
    {
        $attempts = iterator_to_array($this->attempts->recentFirst()->slice(0, $limit));
        $total = count($attempts);
        $published = 0;
        $qualityRejected = 0;
        $providerUnavailable = 0;
        $usableContext = 0;
        $usableContextPublished = 0;
        $fivePlusSources = 0;
        $fivePlusSourcesPublished = 0;
        $tenPlusSources = 0;
        $tenPlusSourcesPublished = 0;
        $sourceTotal = 0;
        $evidenceTotal = 0;
        $durations = [];
        $rejectionCodes = [];
        $fallbackPublished = 0;
        $failuresWithStableReason = 0;
        $failedAttempts = 0;

        foreach ($attempts as $attempt) {
            $isPublished = $attempt->getStatus() === CoachGenerationStatus::PUBLISHED;
            $published += $isPublished ? 1 : 0;
            $qualityRejected += $attempt->getReason() === CoachGenerationReason::QUALITY_REJECTED ? 1 : 0;
            $providerUnavailable += $attempt->getReason() === CoachGenerationReason::PROVIDER_UNAVAILABLE ? 1 : 0;
            $sourceTotal += $attempt->getSourceCount();
            $evidenceTotal += $attempt->getEvidenceCount();

            if (in_array($attempt->getContextStatus(), ['usable', 'strong'], true)) {
                $usableContext++;
                $usableContextPublished += $isPublished ? 1 : 0;
            }

            if ($attempt->getSourceCount() >= 5) {
                $fivePlusSources++;
                $fivePlusSourcesPublished += $isPublished ? 1 : 0;
            }

            if ($attempt->getSourceCount() >= 10) {
                $tenPlusSources++;
                $tenPlusSourcesPublished += $isPublished ? 1 : 0;
            }

            if (!$isPublished) {
                $failedAttempts++;
                $failuresWithStableReason += $attempt->getReason() instanceof CoachGenerationReason ? 1 : 0;
            }

            if ($isPublished && !$this->isPublishedSessionAiValidated($attempt->getSession())) {
                $fallbackPublished++;
            }

            if ($attempt->getStartedAt() !== null && $attempt->getFinishedAt() !== null) {
                $durations[] = max(0, $attempt->getFinishedAt()->getTimestamp() - $attempt->getStartedAt()->getTimestamp());
            }

            $code = $attempt->getQualityRejectionCode();
            if ($code !== null && $code !== '') {
                $rejectionCodes[$code] = ($rejectionCodes[$code] ?? 0) + 1;
            }
        }

        arsort($rejectionCodes);

        $usableSuccessRate = $this->percent($usableContextPublished, $usableContext);
        $durationP95 = $this->p95($durations);
        $stableFailureRate = $this->percent($failuresWithStableReason, $failedAttempts);
        $launchBlockers = [];

        if ($usableContext < self::MIN_USABLE_CONTEXT_ATTEMPTS) {
            $launchBlockers[] = 'minimum_20_usable_context_attempts';
        }

        if ($usableSuccessRate < self::MIN_USABLE_CONTEXT_SUCCESS_RATE) {
            $launchBlockers[] = 'usable_context_success_below_80';
        }

        if ($fallbackPublished > 0) {
            $launchBlockers[] = 'fallback_published';
        }

        if ($failedAttempts > 0 && $stableFailureRate < 100.0) {
            $launchBlockers[] = 'unstable_failure_reason';
        }

        if ($durationP95 > self::MAX_P95_GENERATION_SECONDS) {
            $launchBlockers[] = 'generation_p95_above_45s';
        }

        return [
            'attempt_count' => $total,
            'usable_context_attempt_count' => $usableContext,
            'five_plus_source_attempt_count' => $fivePlusSources,
            'ten_plus_source_attempt_count' => $tenPlusSources,
            'success_rate' => $this->percent($published, $total),
            'usable_context_success_rate' => $usableSuccessRate,
            'five_plus_source_success_rate' => $this->percent($fivePlusSourcesPublished, $fivePlusSources),
            'ten_plus_source_success_rate' => $this->percent($tenPlusSourcesPublished, $tenPlusSources),
            'quality_rejected_rate' => $this->percent($qualityRejected, $total),
            'provider_unavailable_rate' => $this->percent($providerUnavailable, $total),
            'average_source_count' => $total > 0 ? round($sourceTotal / $total, 1) : 0,
            'average_evidence_count' => $total > 0 ? round($evidenceTotal / $total, 1) : 0,
            'duration_p95_seconds' => $durationP95,
            'fallback_published_count' => $fallbackPublished,
            'stable_failure_rate' => $stableFailureRate,
            'launch_threshold_success' => $usableSuccessRate >= self::MIN_USABLE_CONTEXT_SUCCESS_RATE,
            'launch_ready' => $launchBlockers === [],
            'launch_blockers' => $launchBlockers,
            'top_quality_rejection_codes' => array_slice($rejectionCodes, 0, 5, preserve_keys: true),
        ];
    }

    private function isPublishedSessionAiValidated(?object $session): bool
    {
        if (!method_exists($session, 'getContent')) {
            return false;
        }

        $content = $session->getContent();

        return ($content['content_source'] ?? null) === 'ai'
            && ($content['quality_status'] ?? null) === 'ai_validated';
    }

    private function percent(int $value, int $total): float
    {
        return $total > 0 ? round(($value / $total) * 100, 1) : 0.0;
    }

    /**
     * @param list<int> $values
     */
    private function p95(array $values): int
    {
        if ($values === []) {
            return 0;
        }

        sort($values);
        $index = (int) ceil(count($values) * 0.95) - 1;

        return $values[max(0, min($index, count($values) - 1))];
    }
}
