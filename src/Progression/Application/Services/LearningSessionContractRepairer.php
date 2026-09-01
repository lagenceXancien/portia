<?php

declare(strict_types=1);

namespace Progression\Application\Services;

final class LearningSessionContractRepairer
{
    private const FINAL_ASSESSMENT = 'final_assessment';

    /**
     * @param array<string,mixed> $contract
     * @param array<string,mixed> $plan
     * @return array<string,mixed>
     */
    public function repair(array $contract, array $plan, ?string $failureMessage = null): array
    {
        $evidenceIds = $this->stringList($plan['evidence_ids'] ?? []);
        $sourceSnippet = $this->firstSourceSnippet($plan);

        if ($evidenceIds === [] || $sourceSnippet === '') {
            return $contract;
        }

        $original = $contract;
        $activities = is_array($contract['activities'] ?? null) ? array_values($contract['activities']) : [];
        $planTypes = $this->stringList($plan['activity_types'] ?? []);

        $activities = $this->repairActivities($activities, $planTypes, $evidenceIds, $sourceSnippet);
        $activities = $this->ensureRequiredActivities($activities, $planTypes, $evidenceIds, $sourceSnippet);
        $activities = $this->normalizePositions($activities);

        $contract['activities'] = $activities;

        if (!is_array($contract['memory_seed'] ?? null)) {
            $contract['memory_seed'] = [];
        }

        if ($contract !== $original) {
            $contract['session_repair_count'] = (int) ($contract['session_repair_count'] ?? 0) + 1;
            if ($failureMessage !== null && trim($failureMessage) !== '') {
                $contract['session_repair_reason'] = trim($failureMessage);
            }
        }

        return $contract;
    }

    /**
     * @param list<mixed> $activities
     * @param list<string> $planTypes
     * @param list<string> $evidenceIds
     * @return list<array<string,mixed>>
     */
    private function repairActivities(array $activities, array $planTypes, array $evidenceIds, string $sourceSnippet): array
    {
        $allowed = array_fill_keys($planTypes, true);
        $repaired = [];

        foreach ($activities as $index => $activity) {
            if (!is_array($activity)) {
                continue;
            }

            $type = is_string($activity['type'] ?? null) && isset($allowed[$activity['type']])
                ? $activity['type']
                : ($planTypes[$index] ?? 'diagnostic_probe');
            $payload = is_array($activity['payload'] ?? null) ? $activity['payload'] : [];
            $payload = $this->repairPayload($payload, $evidenceIds, $sourceSnippet);

            $activity['id'] = is_string($activity['id'] ?? null) && trim($activity['id']) !== ''
                ? trim($activity['id'])
                : 'activity-' . ($index + 1);
            $activity['type'] = $type;
            $activity['title'] = $this->repairTitle((string) ($activity['title'] ?? ''), $type, $index + 1);
            $activity['instruction'] = $this->repairInstruction((string) ($activity['instruction'] ?? ''), $type);
            $activity = $this->repairInteraction($activity, $type, $payload);
            $activity['payload'] = $payload;
            $activity['hidden_rubric'] = $this->repairRubric(
                is_array($activity['hidden_rubric'] ?? null) ? $activity['hidden_rubric'] : []
            );

            $repaired[] = $activity;
        }

        return $repaired;
    }

    /**
     * @param list<array<string,mixed>> $activities
     * @param list<string> $planTypes
     * @param list<string> $evidenceIds
     * @return list<array<string,mixed>>
     */
    private function ensureRequiredActivities(
        array $activities,
        array $planTypes,
        array $evidenceIds,
        string $sourceSnippet
    ): array {
        $types = array_values(array_filter(
            $planTypes,
            static fn(string $type): bool => $type !== self::FINAL_ASSESSMENT
        ));

        while (count($activities) < 2 && $types !== []) {
            $type = $types[count($activities) % count($types)];
            $activities[] = $this->activity($type, count($activities) + 1, $evidenceIds, $sourceSnippet);
        }

        $finalActivities = [];
        $withoutFinal = [];
        foreach ($activities as $activity) {
            if (($activity['type'] ?? null) === self::FINAL_ASSESSMENT) {
                $finalActivities[] = $activity;
                continue;
            }

            $withoutFinal[] = $activity;
        }

        if (in_array(self::FINAL_ASSESSMENT, $planTypes, true)) {
            $final = $finalActivities[0] ?? $this->activity(self::FINAL_ASSESSMENT, count($withoutFinal) + 1, $evidenceIds, $sourceSnippet);
            $activities = [...$withoutFinal, $final];
        }

        while (count($activities) < 3 && $types !== []) {
            array_splice(
                $activities,
                max(0, count($activities) - 1),
                0,
                [$this->activity($types[(count($activities) - 1) % count($types)], count($activities), $evidenceIds, $sourceSnippet)]
            );
        }

        return $activities;
    }

    /**
     * Repairs only mechanical interaction defects: a missing interaction_type
     * with an obvious mapping, a derivable interaction_payload, or a missing
     * voice text fallback. Never invents business content.
     *
     * @param array<string,mixed> $activity
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function repairInteraction(array $activity, string $type, array $payload): array
    {
        $instruction = (string) ($activity['instruction'] ?? '');
        $interactionType = is_string($activity['interaction_type'] ?? null) ? trim($activity['interaction_type']) : '';
        $interactionPayload = is_array($activity['interaction_payload'] ?? null) ? $activity['interaction_payload'] : [];

        if ($interactionType === '' || !LearningInteractionContract::isSupported($interactionType)) {
            $interactionType = LearningInteractionContract::inferType($type, $payload);
        }

        $interactionPayload = LearningInteractionContract::ensureVoiceFallback($interactionType, $interactionPayload);

        try {
            LearningInteractionContract::validate($interactionType, $interactionPayload);
        } catch (\InvalidArgumentException) {
            $derived = LearningInteractionContract::derive($interactionType, $payload, $instruction);

            if ($derived === null && $interactionType !== LearningInteractionContract::FREE_TEXT) {
                $interactionType = LearningInteractionContract::FREE_TEXT;
                $derived = LearningInteractionContract::derive($interactionType, $payload, $instruction);
            }

            $interactionPayload = $derived ?? [];
        }

        $activity['interaction_type'] = $interactionType;
        $activity['interaction_payload'] = $interactionPayload;
        $activity['interaction_mode'] = $interactionType;

        return $activity;
    }

    /**
     * @param array<string,mixed> $payload
     * @param list<string> $evidenceIds
     * @return array<string,mixed>
     */
    private function repairPayload(array $payload, array $evidenceIds, string $sourceSnippet): array
    {
        $ids = $payload['evidence_ids'] ?? null;

        if (!is_array($ids) || $ids === []) {
            $payload['evidence_ids'] = array_slice($evidenceIds, 0, min(2, count($evidenceIds)));
        }

        if (!$this->hasUsefulString($payload['situation'] ?? null)) {
            $payload['situation'] = $sourceSnippet;
        }

        if (!$this->hasExpectedOutput($payload)) {
            $payload['expected_output'] = 'Une reponse professionnelle, actionnable et reliee a la situation source.';
        }

        return $payload;
    }

    /**
     * @param array<string,mixed> $rubric
     * @return array<string,mixed>
     */
    private function repairRubric(array $rubric): array
    {
        if (!is_array($rubric['criteria'] ?? null) || $rubric['criteria'] === []) {
            $rubric['criteria'] = ['context_alignment', 'business_relevance', 'action_quality'];
        }

        if (!$this->hasUsefulString($rubric['minimum_quality_bar'] ?? null)) {
            $rubric['minimum_quality_bar'] = 'La reponse doit reprendre le contexte source, produire une action claire et rester exploitable.';
        }

        if (!is_array($rubric['reject_if'] ?? null) || $rubric['reject_if'] === []) {
            $rubric['reject_if'] = ['generic_answer', 'no_source_context', 'no_user_action'];
        }

        return $rubric;
    }

    /**
     * @param list<string> $evidenceIds
     * @return array<string,mixed>
     */
    private function activity(string $type, int $position, array $evidenceIds, string $sourceSnippet): array
    {
        $payload = [
            'evidence_ids' => array_slice($evidenceIds, 0, min(2, count($evidenceIds))),
            'situation' => $sourceSnippet,
            'expected_output' => 'Une reponse professionnelle, actionnable et reliee a la situation source.',
        ];
        $instruction = $this->repairInstruction('', $type);

        return [
            'id' => 'repaired-' . $type . '-' . $position,
            'type' => $type,
            'title' => $this->repairTitle('', $type, $position),
            'instruction' => $instruction,
            'interaction_mode' => LearningInteractionContract::FREE_TEXT,
            'interaction_type' => LearningInteractionContract::FREE_TEXT,
            'interaction_payload' => LearningInteractionContract::derive(
                LearningInteractionContract::FREE_TEXT,
                $payload,
                $instruction
            ) ?? [],
            'payload' => $payload,
            'hidden_rubric' => $this->repairRubric([]),
            'position' => $position,
        ];
    }

    private function repairTitle(string $title, string $type, int $position): string
    {
        $title = trim($title);
        if (mb_strlen($title) >= 4 && !str_starts_with(mb_strtolower($title), 'activity ')) {
            return $title;
        }

        return match ($type) {
            self::FINAL_ASSESSMENT => 'Synthese finale',
            'project_triage', 'decision_audit', 'prioritization_drill' => 'Decision priorisee',
            'translation_drill', 'phrase_builder', 'rewrite_task' => 'Formulation professionnelle',
            default => 'Mise en situation ' . $position,
        };
    }

    private function repairInstruction(string $instruction, string $type): string
    {
        $instruction = trim($instruction);
        if (mb_strlen($instruction) >= 20 && $this->requiresAction($instruction)) {
            return $instruction;
        }

        return match ($type) {
            self::FINAL_ASSESSMENT => 'Redigez une synthese finale exploitable a partir de la situation source.',
            'translation_drill' => 'Traduisez la situation source en anglais professionnel utilisable.',
            'choice_challenge' => 'Choisissez la meilleure reponse et justifiez votre choix avec le contexte source.',
            default => 'Produisez une reponse concrete, professionnelle et directement reliee au contexte source.',
        };
    }

    private function requiresAction(string $instruction): bool
    {
        $text = $this->normalize($instruction);

        foreach ([
            'analysez',
            'choisissez',
            'expliquez',
            'formulez',
            'justifiez',
            'priorisez',
            'produisez',
            'redigez',
            'repondez',
            'traduisez',
        ] as $verb) {
            if (str_contains($text, $verb)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array<string,mixed>> $activities
     * @return list<array<string,mixed>>
     */
    private function normalizePositions(array $activities): array
    {
        foreach ($activities as $index => &$activity) {
            $activity['position'] = $index + 1;
        }

        return $activities;
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function hasExpectedOutput(array $payload): bool
    {
        foreach (['expected_output', 'question', 'application_prompt', 'source_text', 'items', 'options', 'message'] as $key) {
            $value = $payload[$key] ?? null;
            if ($this->hasUsefulString($value) || (is_array($value) && $value !== [])) {
                return true;
            }
        }

        return false;
    }

    private function hasUsefulString(mixed $value): bool
    {
        return is_string($value) && mb_strlen(trim($value)) >= 12;
    }

    /**
     * @param array<string,mixed> $plan
     */
    private function firstSourceSnippet(array $plan): string
    {
        foreach ($this->stringList($plan['source_snippets'] ?? []) as $snippet) {
            return $snippet;
        }

        if (is_array($plan['evidence'] ?? null)) {
            foreach ($plan['evidence'] as $item) {
                if (!is_array($item)) {
                    continue;
                }

                $text = trim(implode(' ', array_filter([
                    (string) ($item['title'] ?? ''),
                    (string) ($item['excerpt'] ?? ''),
                ])));

                if ($text !== '') {
                    return $text;
                }
            }
        }

        return '';
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $values): array
    {
        if (!is_array($values)) {
            return [];
        }

        $strings = [];
        foreach ($values as $value) {
            if (is_string($value) && trim($value) !== '') {
                $strings[] = trim($value);
            }
        }

        return array_values($strings);
    }

    private function normalize(string $value): string
    {
        $value = mb_strtolower($value);

        return strtr($value, [
            'à' => 'a', 'â' => 'a', 'ä' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i',
            'ô' => 'o', 'ö' => 'o',
            'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'ç' => 'c',
        ]);
    }
}
