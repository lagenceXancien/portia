<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use Progression\Domain\Entities\LearningActivityAttemptEntity;

class AttemptPublicationPolicy
{
    public function isPublishable(LearningActivityAttemptEntity $attempt): bool
    {
        $evaluation = $attempt->getEvaluationJson();

        return ($evaluation['evaluation_source'] ?? null) === 'ai'
            && ($evaluation['quality_status'] ?? null) === 'ai_validated';
    }

    public function status(LearningActivityAttemptEntity $attempt): string
    {
        return $this->isPublishable($attempt) ? 'validated' : 'pending';
    }

    /**
     * @return array<string,mixed>|null
     */
    public function publicEvaluation(LearningActivityAttemptEntity $attempt): ?array
    {
        if (!$this->isPublishable($attempt)) {
            return null;
        }

        $evaluation = $attempt->getEvaluationJson();
        unset(
            $evaluation['evaluation_source'],
            $evaluation['quality_status'],
            $evaluation['fallback_reason']
        );

        return $evaluation;
    }
}
