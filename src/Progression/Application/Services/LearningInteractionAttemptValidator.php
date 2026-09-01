<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use Progression\Domain\Entities\LearningActivityEntity;

final class LearningInteractionAttemptValidator
{
    public function validate(
        LearningActivityEntity $activity,
        ?string $answerText = null,
        ?array $answerJson = null
    ): void {
        $type = LearningInteractionContract::isSupported($activity->getInteractionMode())
            ? $activity->getInteractionMode()
            : LearningInteractionContract::FREE_TEXT;
        $payload = $this->interactionPayload($activity, $type);

        match ($type) {
            LearningInteractionContract::MULTIPLE_CHOICE => $this->validateMultipleChoice($payload, $answerJson),
            LearningInteractionContract::CHECKBOX_LIST => $this->validateCheckboxList($payload, $answerJson),
            LearningInteractionContract::DRAG_SORT => $this->validateDragSort($payload, $answerJson),
            LearningInteractionContract::MATCHING_CARDS => $this->validateMatchingCards($payload, $answerJson),
            LearningInteractionContract::DECISION_MATRIX => $this->validateDecisionMatrix($payload, $answerJson),
            LearningInteractionContract::VOICE_ANSWER,
            LearningInteractionContract::LISTEN_REPEAT => $this->validateVoiceAttempt($answerText, $answerJson),
            LearningInteractionContract::CONVERSATION_ROLEPLAY => $this->validateConversationRoleplay($payload, $answerJson),
            default => $this->validateFreeText($payload, $answerText, $answerJson),
        };
    }

    /**
     * @return array<string,mixed>
     */
    private function interactionPayload(LearningActivityEntity $activity, string $type): array
    {
        $payload = $activity->getPayload();
        $stored = $payload['interaction_payload'] ?? null;

        if (is_array($stored) && $stored !== []) {
            return LearningInteractionContract::ensureVoiceFallback($type, $stored);
        }

        if ($type !== LearningInteractionContract::FREE_TEXT) {
            $derived = LearningInteractionContract::derive($type, $payload, $activity->getInstruction());
            if (is_array($derived) && $derived !== []) {
                return LearningInteractionContract::ensureVoiceFallback($type, $derived);
            }
        }

        return LearningInteractionContract::derive(
            LearningInteractionContract::FREE_TEXT,
            $payload,
            $activity->getInstruction()
        ) ?? [];
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<string,mixed>|null $answerJson
     */
    private function validateMultipleChoice(array $payload, ?array $answerJson): void
    {
        $selected = $this->stringList($answerJson['selected_option_ids'] ?? null, 'selected_option_ids');
        if (count($selected) !== 1) {
            $this->fail('invalid_selection_count', 'selected_option_ids', 'Choisis une seule option.');
        }

        $this->assertKnownIds($selected, $this->ids($payload['options'] ?? null), 'selected_option_ids');
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<string,mixed>|null $answerJson
     */
    private function validateCheckboxList(array $payload, ?array $answerJson): void
    {
        $selected = $this->stringList($answerJson['selected_option_ids'] ?? null, 'selected_option_ids');
        $min = max(1, (int) ($payload['min_selected'] ?? 1));

        if (count($selected) < $min) {
            $this->fail('not_enough_selected_options', 'selected_option_ids', 'Sélectionne les options demandées.');
        }

        $this->assertNoDuplicates($selected, 'selected_option_ids');
        $this->assertKnownIds($selected, $this->ids($payload['options'] ?? null), 'selected_option_ids');
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<string,mixed>|null $answerJson
     */
    private function validateDragSort(array $payload, ?array $answerJson): void
    {
        $ordered = $this->stringList($answerJson['ordered_item_ids'] ?? null, 'ordered_item_ids');
        $expected = $this->ids($payload['items'] ?? null);

        if ($expected === [] || count($ordered) !== count($expected)) {
            $this->fail('invalid_item_order', 'ordered_item_ids', 'Classe tous les éléments proposés.');
        }

        $this->assertNoDuplicates($ordered, 'ordered_item_ids');

        if ($this->sorted($ordered) !== $this->sorted($expected)) {
            $this->fail('unknown_item_id', 'ordered_item_ids', 'Le classement contient un élément inconnu.');
        }
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<string,mixed>|null $answerJson
     */
    private function validateMatchingCards(array $payload, ?array $answerJson): void
    {
        $matches = $answerJson['matches'] ?? null;
        $pairs = $this->matchingPairs($answerJson['matched_pairs'] ?? null);

        if ((!is_array($matches) || $matches === []) && $pairs === []) {
            $this->fail('missing_matches', 'matches', 'Associe toutes les cartes.');
        }

        $leftIds = $this->ids($payload['left'] ?? null);
        $rightIds = $this->ids($payload['right'] ?? null);

        if ($pairs !== []) {
            $matchedLeft = [];
            $matchedRight = [];

            foreach ($pairs as $pair) {
                $matchedLeft[] = $pair['left_id'];
                $matchedRight[] = $pair['right_id'];
            }
        } else {
            $matchedLeft = array_map('strval', array_keys($matches));
            $matchedRight = [];

            foreach ($matches as $left => $right) {
                if (!is_string($right) && !is_int($right)) {
                    $this->fail('invalid_match_value', 'matches', 'Une association est invalide.');
                }

                $matchedRight[] = trim((string) $right);
            }
        }

        if ($this->sorted($matchedLeft) !== $this->sorted($leftIds)) {
            $this->fail('missing_left_match', 'matches', 'Associe chaque carte de gauche.');
        }

        $this->assertKnownIds($matchedLeft, $leftIds, 'matches');
        $this->assertKnownIds($matchedRight, $rightIds, 'matches');
        $this->assertAllowedIdUsage($matchedRight, $rightIds, 'matches');
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<string,mixed>|null $answerJson
     */
    private function validateDecisionMatrix(array $payload, ?array $answerJson): void
    {
        $scores = $answerJson['matrix_scores'] ?? null;
        if (!is_array($scores) || $scores === []) {
            $this->fail('missing_matrix_scores', 'matrix_scores', 'Complète la matrice.');
        }

        $items = $this->ids($payload['items'] ?? null);
        $axes = is_array($payload['axes'] ?? null) ? $payload['axes'] : [];

        foreach ($items as $itemId) {
            if (!is_array($scores[$itemId] ?? null)) {
                $this->fail('missing_matrix_item', 'matrix_scores', 'Complète chaque ligne de la matrice.');
            }

            foreach ($axes as $axis) {
                if (!is_array($axis) || !is_string($axis['id'] ?? null)) {
                    continue;
                }

                $axisId = trim((string) $axis['id']);
                $scale = max(1, (int) ($axis['scale'] ?? 5));
                $value = $scores[$itemId][$axisId] ?? null;

                if (!$this->isIntegerLike($value) || (int) $value < 1 || (int) $value > $scale) {
                    $this->fail('invalid_matrix_score', 'matrix_scores', 'Choisis une valeur valide pour chaque critère.');
                }
            }
        }
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<string,mixed>|null $answerJson
     */
    private function validateConversationRoleplay(array $payload, ?array $answerJson): void
    {
        $turns = $answerJson['conversation_turns'] ?? null;
        if (!is_array($turns) || $turns === []) {
            $this->fail('missing_conversation_turns', 'conversation_turns', 'Envoie au moins une réponse dans la conversation.');
        }

        $userTurns = 0;
        $maxTurns = max(1, (int) ($payload['max_turns'] ?? 6));

        foreach (array_values($turns) as $turn) {
            if (!is_array($turn)) {
                $this->fail('invalid_conversation_turn', 'conversation_turns', 'Un tour de conversation est invalide.');
            }

            $role = $turn['role'] ?? null;
            $text = $turn['text'] ?? null;

            if (!in_array($role, ['assistant', 'user'], true)) {
                $this->fail('invalid_conversation_role', 'conversation_turns', 'Un rôle de conversation est invalide.');
            }

            if (!is_string($text) || trim($text) === '' || mb_strlen(trim($text)) > 2000) {
                $this->fail('invalid_conversation_text', 'conversation_turns', 'Chaque message doit contenir un texte valide.');
            }

            $userTurns += $role === 'user' ? 1 : 0;
        }

        if ($userTurns < 1) {
            $this->fail('missing_user_turn', 'conversation_turns', 'Réponds au moins une fois dans la conversation.');
        }

        if ($userTurns > $maxTurns || count($turns) > ($maxTurns * 2 + 1)) {
            $this->fail('too_many_conversation_turns', 'conversation_turns', 'La conversation dépasse le nombre de tours prévu.');
        }
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<string,mixed>|null $answerJson
     */
    private function validateFreeText(array $payload, ?string $answerText, ?array $answerJson): void
    {
        $text = trim((string) ($answerText ?? $answerJson['text'] ?? ''));
        $min = max(1, (int) ($payload['min_length'] ?? 1));
        $max = max($min, (int) ($payload['max_length'] ?? 5000));

        if (mb_strlen($text) < $min) {
            $this->fail('answer_too_short', 'answer_text', 'Écris une réponse exploitable avant de valider.');
        }

        if (mb_strlen($text) > $max) {
            $this->fail('answer_too_long', 'answer_text', 'Ta réponse dépasse la longueur prévue.');
        }
    }

    /**
     * @param array<string,mixed>|null $answerJson
     */
    private function validateVoiceAttempt(?string $answerText, ?array $answerJson): void
    {
        $text = trim((string) ($answerText ?? $answerJson['text'] ?? $answerJson['transcript'] ?? ''));
        if ($text !== '') {
            return;
        }

        foreach (['audio_url', 'audio_blob_id'] as $key) {
            $value = $answerJson[$key] ?? null;
            if (is_string($value) && trim($value) !== '' && mb_strlen(trim($value)) <= 2048) {
                return;
            }
        }

        $this->fail('missing_voice_answer', 'transcript', 'Enregistre ta réponse ou utilise la saisie texte.');
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value, string $field): array
    {
        if (!is_array($value) || $value === [] || !$this->isList($value)) {
            $this->fail('invalid_list', $field, 'La réponse ne correspond pas à cette activité.');
        }

        $strings = [];
        foreach ($value as $item) {
            if (!is_string($item) && !is_int($item)) {
                $this->fail('invalid_list_item', $field, 'La réponse contient une valeur invalide.');
            }

            $item = trim((string) $item);
            if ($item === '') {
                $this->fail('invalid_list_item', $field, 'La réponse contient une valeur vide.');
            }

            $strings[] = $item;
        }

        return $strings;
    }

    /**
     * @return list<string>
     */
    private function ids(mixed $items): array
    {
        if (!is_array($items)) {
            return [];
        }

        $ids = [];
        foreach ($items as $item) {
            $id = is_array($item) ? ($item['id'] ?? null) : null;

            if ((!is_string($id) && !is_int($id)) || trim((string) $id) === '') {
                continue;
            }

            $ids[] = trim((string) $id);
        }

        return $ids;
    }

    /**
     * @param list<string> $submitted
     * @param list<string> $known
     */
    private function assertKnownIds(array $submitted, array $known, string $field): void
    {
        if ($known === []) {
            $this->fail('missing_interaction_contract', $field, 'Cette activité ne peut pas encore recevoir ce type de réponse.');
        }

        foreach ($submitted as $id) {
            if (!in_array($id, $known, true)) {
                $this->fail('unknown_option_id', $field, 'La réponse contient un choix inconnu.');
            }
        }
    }

    /**
     * @param list<string> $values
     */
    private function assertNoDuplicates(array $values, string $field): void
    {
        if (count($values) !== count(array_unique($values))) {
            $this->fail('duplicate_answer_id', $field, 'La réponse contient un doublon.');
        }
    }

    /**
     * @return list<array{left_id:string,right_id:string}>
     */
    private function matchingPairs(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        if (!is_array($value) || $value === [] || !$this->isList($value)) {
            $this->fail('invalid_match_pairs', 'matched_pairs', 'Les associations ne correspondent pas à cette activité.');
        }

        $pairs = [];
        foreach ($value as $pair) {
            if (!is_array($pair)) {
                $this->fail('invalid_match_pair', 'matched_pairs', 'Une association est invalide.');
            }

            $left = $pair['left_id'] ?? null;
            $right = $pair['right_id'] ?? null;

            if ((!is_string($left) && !is_int($left)) || (!is_string($right) && !is_int($right))) {
                $this->fail('invalid_match_pair', 'matched_pairs', 'Une association est invalide.');
            }

            $left = trim((string) $left);
            $right = trim((string) $right);

            if ($left === '' || $right === '') {
                $this->fail('invalid_match_pair', 'matched_pairs', 'Une association est vide.');
            }

            $pairs[] = ['left_id' => $left, 'right_id' => $right];
        }

        return $pairs;
    }

    /**
     * @param list<string> $submitted
     * @param list<string> $known
     */
    private function assertAllowedIdUsage(array $submitted, array $known, string $field): void
    {
        $allowed = array_count_values($known);
        $used = array_count_values($submitted);

        foreach ($used as $id => $count) {
            if ($count > ($allowed[$id] ?? 0)) {
                $this->fail('duplicate_answer_id', $field, 'La réponse contient un doublon.');
            }
        }
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        sort($values);
        return $values;
    }

    private function isIntegerLike(mixed $value): bool
    {
        return is_int($value) || (is_string($value) && ctype_digit($value));
    }

    private function isList(array $value): bool
    {
        return array_keys($value) === range(0, count($value) - 1);
    }

    private function fail(string $reason, string $field, string $message): never
    {
        throw new LearningInteractionAttemptValidationException($reason, $field, $message);
    }
}
