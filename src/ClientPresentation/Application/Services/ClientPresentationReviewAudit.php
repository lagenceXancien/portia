<?php

declare(strict_types=1);

namespace ClientPresentation\Application\Services;

use ClientPresentation\Domain\Entities\ClientPresentationEntity;

final class ClientPresentationReviewAudit
{
    private const HISTORY_LIMIT = 20;

    public function __construct(private ?\AgentWork\Application\MissionSourceEvents $missionEvents = null)
    {
    }

    /** Once the client's answer is saved: the folder's routines that listen to it start (trou n°12). */
    public function answered(ClientPresentationEntity $presentation, string $status, string $message): void
    {
        $this->missionEvents?->presentationReviewed($presentation, $status, $message);
    }

    public function record(
        ClientPresentationEntity $presentation,
        string $status,
        string $actorType,
        string $actorId,
        bool $hasMessage = false
    ): array {
        $actorType = in_array($actorType, ['user', 'recipient'], true)
            ? $actorType
            : 'system';
        $entry = [
            'status' => $status,
            'actor_type' => $actorType,
            'actor_ref' => substr(hash('sha256', trim($actorType) . '|' . trim($actorId)), 0, 24),
            'has_message' => $hasMessage,
            'changed_at' => date(DATE_ATOM),
        ];

        $metadata = $presentation->getMetadata();
        $review = is_array($metadata['review'] ?? null) ? $metadata['review'] : [];
        $history = is_array($review['history'] ?? null) ? $review['history'] : [];
        array_unshift($history, $entry);

        $metadata['review'] = array_replace($entry, [
            'history' => array_slice($history, 0, self::HISTORY_LIMIT),
        ]);

        $presentation->setMetadata($metadata);

        return $entry;
    }
}
