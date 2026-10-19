<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use InvalidArgumentException;

/**
 * Defines the public interaction contract of a learning activity.
 *
 * The AI never produces free-form UI: it produces an interaction_type plus a
 * structured interaction_payload that the Avatawork frontend renders with its
 * own native components. This class is the single source of truth for the
 * supported types, their payload schemas and the deterministic fallbacks the
 * repairer is allowed to apply.
 */
final class LearningInteractionContract
{
    public const FREE_TEXT = 'free_text';
    public const MULTIPLE_CHOICE = 'multiple_choice';
    public const CHECKBOX_LIST = 'checkbox_list';
    public const DRAG_SORT = 'drag_sort';
    public const MATCHING_CARDS = 'matching_cards';
    public const DECISION_MATRIX = 'decision_matrix';
    public const VOICE_ANSWER = 'voice_answer';
    public const LISTEN_REPEAT = 'listen_repeat';
    public const CONVERSATION_ROLEPLAY = 'conversation_roleplay';

    public const TYPES = [
        self::FREE_TEXT,
        self::MULTIPLE_CHOICE,
        self::CHECKBOX_LIST,
        self::DRAG_SORT,
        self::MATCHING_CARDS,
        self::DECISION_MATRIX,
        self::VOICE_ANSWER,
        self::LISTEN_REPEAT,
        self::CONVERSATION_ROLEPLAY,
    ];

    public const VOICE_TYPES = [
        self::VOICE_ANSWER,
        self::LISTEN_REPEAT,
        self::CONVERSATION_ROLEPLAY,
    ];

    public static function isSupported(string $type): bool
    {
        return in_array($type, self::TYPES, true);
    }

    /**
     * Preferred interaction types per coach type, used to steer the AI
     * generation prompts. Every coach keeps access to all types.
     *
     * @return list<string>
     */
    public static function preferredForCoach(string $coachType): array
    {
        return match ($coachType) {
            'professional_english' => [
                self::LISTEN_REPEAT,
                self::VOICE_ANSWER,
                self::MATCHING_CARDS,
                self::MULTIPLE_CHOICE,
            ],
            'project_coach', 'productivity_coach', 'strategy_coach' => [
                self::DRAG_SORT,
                self::DECISION_MATRIX,
                self::CHECKBOX_LIST,
                self::FREE_TEXT,
            ],
            'sales_coach', 'customer_success_coach', 'communication_coach', 'leadership_coach' => [
                self::CONVERSATION_ROLEPLAY,
                self::MULTIPLE_CHOICE,
                self::VOICE_ANSWER,
                self::CHECKBOX_LIST,
            ],
            default => [
                self::MULTIPLE_CHOICE,
                self::CHECKBOX_LIST,
                self::DRAG_SORT,
                self::FREE_TEXT,
            ],
        };
    }

    /**
     * Validates an interaction payload against the schema of its type.
     *
     * @param array<string,mixed> $payload
     * @throws InvalidArgumentException
     */
    public static function validate(string $type, array $payload): void
    {
        if (!self::isSupported($type)) {
            throw new InvalidArgumentException(sprintf('Activity interaction_type "%s" is not supported.', $type));
        }

        if ($payload === []) {
            throw new InvalidArgumentException('Activity interaction_payload must not be empty.');
        }

        match ($type) {
            self::FREE_TEXT => self::validateFreeText($payload),
            self::MULTIPLE_CHOICE => self::validateOptionList($payload, 'multiple_choice'),
            self::CHECKBOX_LIST => self::validateOptionList($payload, 'checkbox_list'),
            self::DRAG_SORT => self::validateDragSort($payload),
            self::MATCHING_CARDS => self::validateMatchingCards($payload),
            self::DECISION_MATRIX => self::validateDecisionMatrix($payload),
            self::VOICE_ANSWER => self::validateVoiceAnswer($payload),
            self::LISTEN_REPEAT => self::validateListenRepeat($payload),
            self::CONVERSATION_ROLEPLAY => self::validateConversationRoleplay($payload),
        };
    }

    /**
     * Deterministically maps a business activity type to the interaction type
     * the repairer may apply when the AI omitted it. Falls back to free_text
     * when no obvious mapping exists for the available payload data.
     *
     * @param array<string,mixed> $activityPayload
     */
    public static function inferType(string $activityType, array $activityPayload): string
    {
        $hasOptions = self::labeledList($activityPayload['options'] ?? null) !== null;
        $hasItems = self::labeledList($activityPayload['items'] ?? null) !== null;

        return match (true) {
            $activityType === 'choice_challenge' && $hasOptions => self::MULTIPLE_CHOICE,
            in_array($activityType, ['prioritization_drill', 'project_triage'], true) && $hasItems => self::DRAG_SORT,
            default => self::FREE_TEXT,
        };
    }

    /**
     * Mechanically derives an interaction payload from the business payload.
     * Only deterministic derivations are allowed: the repairer must never
     * invent business content.
     *
     * @param array<string,mixed> $activityPayload
     * @return array<string,mixed>|null
     */
    public static function derive(string $type, array $activityPayload, string $instruction = ''): ?array
    {
        switch ($type) {
            case self::FREE_TEXT:
                $points = [];
                foreach (['expected_output', 'success_bar', 'objective'] as $key) {
                    $value = $activityPayload[$key] ?? null;
                    if (is_string($value) && trim($value) !== '') {
                        $points[] = trim($value);
                    }
                }

                // English source text, stored as is (this also runs in the cron):
                // LearningActivityResource translates it when it is displayed.
                return [
                    'placeholder' => 'Write your answer...',
                    'min_length' => 20,
                    'max_length' => 1200,
                    'supporting_points' => $points,
                ];

            case self::MULTIPLE_CHOICE:
            case self::CHECKBOX_LIST:
                $options = self::labeledList($activityPayload['options'] ?? null);
                if ($options === null || count($options) < 2) {
                    return null;
                }

                $question = self::firstString($activityPayload, ['question', 'decision_required', 'expected_output'])
                    ?? trim($instruction);
                if ($question === '') {
                    return null;
                }

                $payload = ['question' => $question, 'options' => $options];

                return $type === self::CHECKBOX_LIST
                    ? $payload + ['min_selected' => 1]
                    : $payload + ['allow_explanation' => false];

            case self::DRAG_SORT:
                $items = self::labeledList($activityPayload['items'] ?? null);
                if ($items === null || count($items) < 2) {
                    return null;
                }

                $sortInstruction = self::firstString($activityPayload, ['ranking_criteria', 'expected_output'])
                    ?? trim($instruction);
                if ($sortInstruction === '') {
                    return null;
                }

                return ['instruction' => $sortInstruction, 'items' => $items];

            default:
                return null;
        }
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public static function ensureVoiceFallback(string $type, array $payload): array
    {
        if (!in_array($type, self::VOICE_TYPES, true)) {
            return $payload;
        }

        if (($payload['text_fallback'] ?? null) !== true) {
            $payload['text_fallback'] = true;
        }

        if ($type === self::CONVERSATION_ROLEPLAY && ($payload['text_enabled'] ?? null) !== true) {
            $payload['text_enabled'] = true;
        }

        return $payload;
    }

    /**
     * @param array<string,mixed> $payload
     */
    private static function validateFreeText(array $payload): void
    {
        // free_text only requires a usable payload; placeholder and limits are
        // presentation hints with safe frontend defaults.
        if (!is_string($payload['placeholder'] ?? null) && !is_array($payload['supporting_points'] ?? null)) {
            throw new InvalidArgumentException('free_text interaction_payload must provide a placeholder or supporting_points.');
        }
    }

    /**
     * @param array<string,mixed> $payload
     */
    private static function validateOptionList(array $payload, string $label): void
    {
        if (!is_string($payload['question'] ?? null) || trim((string) $payload['question']) === '') {
            throw new InvalidArgumentException(sprintf('%s interaction_payload must contain a question.', $label));
        }

        $options = self::labeledList($payload['options'] ?? null);

        if ($options === null || count($options) < 2) {
            throw new InvalidArgumentException(sprintf('%s interaction_payload must contain at least two options.', $label));
        }
    }

    /**
     * @param array<string,mixed> $payload
     */
    private static function validateDragSort(array $payload): void
    {
        $items = self::labeledList($payload['items'] ?? null);

        if ($items === null || count($items) < 2) {
            throw new InvalidArgumentException('drag_sort interaction_payload must contain at least two items.');
        }
    }

    /**
     * @param array<string,mixed> $payload
     */
    private static function validateMatchingCards(array $payload): void
    {
        $left = self::labeledList($payload['left'] ?? null);
        $right = self::labeledList($payload['right'] ?? null);

        if ($left === null || $right === null || $left === [] || $right === []) {
            throw new InvalidArgumentException('matching_cards interaction_payload must contain left and right card lists.');
        }
    }

    /**
     * @param array<string,mixed> $payload
     */
    private static function validateDecisionMatrix(array $payload): void
    {
        $items = self::labeledList($payload['items'] ?? null);
        $axes = self::labeledList($payload['axes'] ?? null);

        if ($items === null || $items === []) {
            throw new InvalidArgumentException('decision_matrix interaction_payload must contain at least one item.');
        }

        if ($axes === null || $axes === []) {
            throw new InvalidArgumentException('decision_matrix interaction_payload must contain at least one axis.');
        }
    }

    /**
     * @param array<string,mixed> $payload
     */
    private static function validateVoiceAnswer(array $payload): void
    {
        if (!is_string($payload['prompt'] ?? null) || trim((string) $payload['prompt']) === '') {
            throw new InvalidArgumentException('voice_answer interaction_payload must contain a prompt.');
        }

        if (($payload['text_fallback'] ?? null) !== true) {
            throw new InvalidArgumentException('voice_answer interaction_payload must enable text_fallback.');
        }
    }

    /**
     * @param array<string,mixed> $payload
     */
    private static function validateListenRepeat(array $payload): void
    {
        if (!is_string($payload['text_to_speak'] ?? null) || trim((string) $payload['text_to_speak']) === '') {
            throw new InvalidArgumentException('listen_repeat interaction_payload must contain text_to_speak.');
        }

        if (($payload['text_fallback'] ?? null) !== true) {
            throw new InvalidArgumentException('listen_repeat interaction_payload must enable text_fallback.');
        }
    }

    /**
     * @param array<string,mixed> $payload
     */
    private static function validateConversationRoleplay(array $payload): void
    {
        foreach (['scenario', 'assistant_role', 'user_role', 'opening_message'] as $key) {
            if (!is_string($payload[$key] ?? null) || trim((string) $payload[$key]) === '') {
                throw new InvalidArgumentException(sprintf('conversation_roleplay interaction_payload must contain %s.', $key));
            }
        }

        if (($payload['text_enabled'] ?? null) !== true) {
            throw new InvalidArgumentException('conversation_roleplay interaction_payload must enable text_enabled as fallback.');
        }
    }

    /**
     * Normalizes a list of {id,label} objects. Returns null when the value is
     * not such a list.
     *
     * @return list<array<string,mixed>>|null
     */
    private static function labeledList(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        $list = [];

        foreach ($value as $item) {
            if (
                !is_array($item)
                || !is_string($item['id'] ?? null) || trim((string) $item['id']) === ''
                || !is_string($item['label'] ?? null) || trim((string) $item['label']) === ''
            ) {
                return null;
            }

            $list[] = $item;
        }

        return $list;
    }

    /**
     * @param array<string,mixed> $payload
     * @param list<string> $keys
     */
    private static function firstString(array $payload, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $payload[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }
}
