<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\ValueObjects\CoachSessionStatus;

class CoachPublicationPolicy
{
    public function isPublishable(CoachSessionEntity $session, int $minRelevance = 40): bool
    {
        $content = $session->getContent();

        return $session->getStatus() === CoachSessionStatus::READY
            && $session->getSessionType() === LearningSessionContractValidator::SCHEMA_VERSION
            && ($session->getRelevanceScore() ?? 0) >= $minRelevance
            && ($content['content_source'] ?? null) === 'ai'
            && ($content['quality_status'] ?? null) === 'ai_validated';
    }

    public function blockedReason(?CoachSessionEntity $session, int $minRelevance = 40): string
    {
        if (!$session instanceof CoachSessionEntity) {
            return 'generation_pending';
        }

        $content = $session->getContent();

        if ($session->getStatus() !== CoachSessionStatus::READY) {
            return 'session_not_ready';
        }

        if ($session->getSessionType() !== LearningSessionContractValidator::SCHEMA_VERSION) {
            return 'quality_pending';
        }

        if (($session->getRelevanceScore() ?? 0) < $minRelevance) {
            return 'insufficient_relevance';
        }

        if (($content['content_source'] ?? null) !== 'ai' || ($content['quality_status'] ?? null) !== 'ai_validated') {
            return 'quality_pending';
        }

        return 'ready';
    }
}
