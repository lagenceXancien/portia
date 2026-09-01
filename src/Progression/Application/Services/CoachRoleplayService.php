<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use Progression\Domain\Entities\LearningActivityEntity;
use Psr\Log\LoggerInterface;

/**
 * Generates the assistant reply of a conversation_roleplay activity.
 *
 * Returns null when the AI is unavailable or off-script: the frontend then
 * switches to its text fallback instead of showing a simulated reply.
 */
class CoachRoleplayService
{
    public function __construct(
        private ?LoggerInterface $logger = null,
        private ?CoachRuntimeAssistantAdapter $runtimeAdapter = null
    ) {
    }

    /**
     * @param list<array{role:string,text:string}> $turns
     */
    public function reply(LearningActivityEntity $activity, array $turns): ?string
    {
        $payload = $activity->getPayload()['interaction_payload'] ?? [];

        if (!is_array($payload) || trim((string) ($payload['scenario'] ?? '')) === '') {
            return null;
        }

        $maxTurns = max(1, (int) ($payload['max_turns'] ?? 6));
        $userTurns = array_values(array_filter($turns, static fn(array $turn): bool => ($turn['role'] ?? '') === 'user'));

        if ($userTurns === [] || count($userTurns) > $maxTurns) {
            return null;
        }

        if ($this->runtimeAdapter === null) {
            $this->logger?->warning('Coach runtime roleplay adapter is missing.', [
                'activity_id' => (string) $activity->getId(),
            ]);

            return null;
        }

        return $this->replyWithRuntime($activity, $payload, $turns, count($userTurns) >= $maxTurns);
    }

    /**
     * @param array<string,mixed> $payload
     * @param list<array{role:string,text:string}> $turns
     */
    private function replyWithRuntime(
        LearningActivityEntity $activity,
        array $payload,
        array $turns,
        bool $isLastTurn
    ): ?string {
        $goal = $activity->getGoal();
        $result = $this->runtimeAdapter?->runText(
            'roleplay',
            $goal->getWorkspace(),
            $goal->getUser(),
            $this->toPrompt($payload, $turns, $isLastTurn),
            CoachRuntimeAssistantAdapter::metaForGoal($goal) + [
                'coach_activity_id' => (string) $activity->getId(),
            ]
        );

        if (!$result instanceof CoachRuntimeAssistantResult || !$result->isSuccess()) {
            $this->logger?->warning('Coach runtime roleplay reply failed.', [
                'activity_id' => (string) $activity->getId(),
                'status' => $result?->status(),
                'message' => $result?->message(),
            ]);

            return null;
        }

        return trim((string) ($result->payload()['text'] ?? $result->content() ?? '')) ?: null;
    }

    /**
     * @param array<string,mixed> $payload
     * @param list<array{role:string,text:string}> $turns
     */
    private function toPrompt(array $payload, array $turns, bool $isLastTurn): string
    {
        $context = json_encode([
            'scenario' => (string) ($payload['scenario'] ?? ''),
            'assistant_role' => (string) ($payload['assistant_role'] ?? ''),
            'user_role' => (string) ($payload['user_role'] ?? ''),
            'opening_message' => (string) ($payload['opening_message'] ?? ''),
            'turns' => array_values(array_map(
                static fn(array $turn): array => [
                    'role' => (string) ($turn['role'] ?? ''),
                    'text' => (string) ($turn['text'] ?? ''),
                ],
                $turns
            )),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        $closing = $isLastTurn
            ? 'This is the final turn: bring the conversation to a natural, professional close.'
            : 'Keep the conversation going with exactly one realistic reply.';

        return <<<PROMPT
You are playing the "{$this->role($payload)}" role in a professional training roleplay.

Stay strictly in character and inside the scenario. Reply with plain text only — no JSON, no markdown, no commentary, no evaluation of the learner. One short reply (1-3 sentences), in the language of the conversation. {$closing}

Roleplay context:
{$context}
PROMPT;
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function role(array $payload): string
    {
        return trim((string) ($payload['assistant_role'] ?? '')) ?: 'interlocutor';
    }
}
