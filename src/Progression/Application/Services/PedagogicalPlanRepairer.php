<?php

declare(strict_types=1);

namespace Progression\Application\Services;

final class PedagogicalPlanRepairer
{
    private const FINAL_ASSESSMENT = 'final_assessment';

    private const SHARED_ACTIVITY_TYPES = [
        'diagnostic_probe',
        'micro_lesson',
        'memory_flashcard',
        'roleplay_simulation',
        self::FINAL_ASSESSMENT,
    ];

    /**
     * @param array<string,mixed> $plan
     * @param array<string,mixed> $context
     * @return array<string,mixed>
     */
    public function repair(array $plan, array $context, ?string $failureMessage = null): array
    {
        $original = $plan;

        $plan = $this->repairEvidence($plan, $context);
        $plan = $this->repairActivityTypes($plan, $context);
        $plan = $this->repairRules($plan, $context);

        if ($plan !== $original) {
            $plan['planner_repair_count'] = (int) ($plan['planner_repair_count'] ?? 0) + 1;
            if ($failureMessage !== null && trim($failureMessage) !== '') {
                $plan['planner_repair_reason'] = trim($failureMessage);
            }
        }

        return $plan;
    }

    /**
     * @param array<string,mixed> $plan
     * @param array<string,mixed> $context
     * @return array<string,mixed>
     */
    private function repairEvidence(array $plan, array $context): array
    {
        $availableIds = $this->availableEvidenceIds($context);
        if ($availableIds === []) {
            return $plan;
        }

        $availableLookup = array_fill_keys($availableIds, true);
        $ids = array_values(array_filter(
            $this->stringList($plan['evidence_ids'] ?? []),
            static fn(string $id): bool => isset($availableLookup[$id])
        ));

        if ($ids === []) {
            $ids = array_slice($availableIds, 0, min(3, count($availableIds)));
        }

        $plan['evidence_ids'] = array_values(array_unique($ids));
        $businessContext = trim((string) ($plan['business_context'] ?? ''));
        $citesEvidenceId = false;

        foreach ($plan['evidence_ids'] as $id) {
            if (str_contains($businessContext, $id)) {
                $citesEvidenceId = true;
                break;
            }
        }

        if (!$citesEvidenceId) {
            $evidenceId = $plan['evidence_ids'][0];
            $snippet = $this->snippetForEvidence($context, $evidenceId);
            $addition = trim(sprintf('Preuve %s: %s', $evidenceId, $snippet));
            $plan['business_context'] = trim($businessContext . ($businessContext !== '' ? ' | ' : '') . $addition);
        }

        return $plan;
    }

    /**
     * @param array<string,mixed> $plan
     * @param array<string,mixed> $context
     * @return array<string,mixed>
     */
    private function repairActivityTypes(array $plan, array $context): array
    {
        $allowed = $this->stringList($plan['allowed_activity_types'] ?? $context['allowed_activity_types'] ?? []);
        if ($allowed === []) {
            return $plan;
        }

        $allowedLookup = array_fill_keys($allowed, true);
        $types = array_values(array_filter(
            $this->stringList($plan['activity_types'] ?? []),
            static fn(string $type): bool => isset($allowedLookup[$type]) && $type !== self::FINAL_ASSESSMENT
        ));

        $specific = array_values(array_filter(
            $allowed,
            static fn(string $type): bool => !in_array($type, self::SHARED_ACTIVITY_TYPES, true)
        ));

        if ($specific !== [] && array_intersect($specific, $types) === []) {
            array_unshift($types, $specific[0]);
        }

        if (count(array_unique($types)) < 2) {
            foreach ($allowed as $type) {
                if ($type === self::FINAL_ASSESSMENT || in_array($type, $types, true)) {
                    continue;
                }

                $types[] = $type;
                if (count(array_unique($types)) >= 2) {
                    break;
                }
            }
        }

        if (in_array(self::FINAL_ASSESSMENT, $allowed, true)) {
            $types[] = self::FINAL_ASSESSMENT;
        }

        $plan['activity_types'] = array_values(array_slice(array_unique($types), 0, 6));

        if (($plan['activity_types'][array_key_last($plan['activity_types'])] ?? null) !== self::FINAL_ASSESSMENT
            && in_array(self::FINAL_ASSESSMENT, $allowed, true)
        ) {
            $plan['activity_types'][] = self::FINAL_ASSESSMENT;
        }

        return $plan;
    }

    /**
     * @param array<string,mixed> $plan
     * @return array<string,mixed>
     */
    private function repairRules(array $plan, array $context): array
    {
        $rules = $this->stringList($plan['rules'] ?? []);
        $evidenceId = $this->stringList($plan['evidence_ids'] ?? [])[0] ?? null;
        $keywords = $this->sourceKeywords($context, (string) ($evidenceId ?? ''));

        if ($evidenceId !== null) {
            $rules[] = sprintf(
                'Use evidence %s and concrete source words%s in every activity payload.',
                $evidenceId,
                $keywords !== [] ? ' (' . implode(', ', $keywords) . ')' : ''
            );
        } else {
            $rules[] = 'Anchor every activity in concrete authorized evidence ids and source words.';
        }

        $rules[] = 'Reject answers that are generic, unactionable, or detached from the source evidence.';

        $plan['rules'] = array_values(array_unique(array_filter(
            $rules,
            static fn(string $rule): bool => trim($rule) !== ''
        )));

        return $plan;
    }

    /**
     * @param array<string,mixed> $context
     * @return list<string>
     */
    private function sourceKeywords(array $context, string $evidenceId): array
    {
        $text = $this->snippetForEvidence($context, $evidenceId);
        preg_match_all('/[\p{L}\p{N}]{4,}/u', $text, $matches);

        $keywords = [];
        foreach ($matches[0] ?? [] as $token) {
            $normalized = mb_strtolower($token);
            if (in_array($normalized, ['avec', 'dans', 'pour', 'source', 'task', 'evidence'], true)) {
                continue;
            }

            $keywords[$normalized] = true;
            if (count($keywords) >= 4) {
                break;
            }
        }

        return array_keys($keywords);
    }

    /**
     * @param array<string,mixed> $context
     * @return list<string>
     */
    private function availableEvidenceIds(array $context): array
    {
        $ids = $this->stringList($context['evidence_ids'] ?? []);

        if ($ids === [] && is_array($context['evidence'] ?? null)) {
            foreach ($context['evidence'] as $item) {
                if (is_array($item) && is_string($item['evidence_id'] ?? null) && trim($item['evidence_id']) !== '') {
                    $ids[] = trim($item['evidence_id']);
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param array<string,mixed> $context
     */
    private function snippetForEvidence(array $context, string $evidenceId): string
    {
        if (is_array($context['evidence'] ?? null)) {
            foreach ($context['evidence'] as $item) {
                if (!is_array($item) || ($item['evidence_id'] ?? null) !== $evidenceId) {
                    continue;
                }

                return trim(implode(' ', array_filter([
                    (string) ($item['title'] ?? ''),
                    (string) ($item['excerpt'] ?? ''),
                ])));
            }
        }

        foreach ($this->stringList($context['source_snippets'] ?? []) as $snippet) {
            if (str_contains($snippet, $evidenceId)) {
                return $snippet;
            }
        }

        return 'source autorisee selectionnee.';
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
}
