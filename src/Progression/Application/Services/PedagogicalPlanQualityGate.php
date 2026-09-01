<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use InvalidArgumentException;

class PedagogicalPlanQualityGate
{
    private const FINAL_ASSESSMENT = 'final_assessment';
    private const PROFESSIONAL_ENGLISH = 'professional_english';
    private const TRANSLATION_DRILL = 'translation_drill';

    private const SHARED_ACTIVITY_TYPES = [
        'diagnostic_probe',
        'micro_lesson',
        'memory_flashcard',
        'roleplay_simulation',
        self::FINAL_ASSESSMENT,
    ];

    private const COACH_SPECIFIC_ACTIVITY_TYPES = [
        self::PROFESSIONAL_ENGLISH => [
            'cloze_exercise',
            'phrase_builder',
            self::TRANSLATION_DRILL,
            'choice_challenge',
            'rewrite_task',
        ],
        'project_coach' => [
            'project_triage',
            'prioritization_drill',
            'decision_audit',
            'process_builder',
            'action_plan_challenge',
        ],
        'sales_coach' => [
            'objection_handling',
            'choice_challenge',
            'case_study',
            'action_plan_challenge',
        ],
        'leadership_coach' => [
            'management_feedback',
            'decision_audit',
            'case_study',
            'action_plan_challenge',
        ],
        'productivity_coach' => [
            'prioritization_drill',
            'process_builder',
            'action_plan_challenge',
            'decision_audit',
        ],
        'communication_coach' => [
            'choice_challenge',
            'rewrite_task',
            'phrase_builder',
            'management_feedback',
        ],
        'customer_success_coach' => [
            'case_study',
            'decision_audit',
            'objection_handling',
            'action_plan_challenge',
        ],
        'strategy_coach' => [
            'case_study',
            'decision_audit',
            'prioritization_drill',
            'action_plan_challenge',
        ],
        'skill_coach' => [
            'case_study',
            'process_builder',
            'action_plan_challenge',
            'decision_audit',
        ],
    ];

    private const STOP_WORDS = [
        'about',
        'action',
        'avec',
        'dans',
        'des',
        'document',
        'each',
        'elle',
        'elles',
        'evidence',
        'every',
        'for',
        'from',
        'goal',
        'ici',
        'les',
        'leur',
        'leurs',
        'must',
        'next',
        'nous',
        'only',
        'pour',
        'project',
        'que',
        'qui',
        'sans',
        'ses',
        'son',
        'source',
        'sur',
        'task',
        'the',
        'this',
        'une',
        'use',
        'user',
        'vous',
        'with',
    ];

    private const GENERIC_PHRASES = [
        'a professional situation',
        'apply the skill',
        'appliquer la competence',
        'apprendre l anglais',
        'basic lesson',
        'contexte fourni',
        'cours generique',
        'generic course',
        'generic lesson',
        'improve the skill',
        'learn english',
        'learn the basics',
        'lecon generique',
        'practice the skill',
        'professional situation',
        'provided context',
        'review the vocabulary',
        'source snippets',
        'situation professionnelle',
        'translate one real work sentence',
        'use authorized source snippets',
        'use the provided context',
        'utiliser le contexte',
        'work context',
    ];

    private const ACTION_VERBS = [
        'analyze',
        'arbitrate',
        'build',
        'choose',
        'clarify',
        'compose',
        'decide',
        'diagnose',
        'formulate',
        'prioritize',
        'produce',
        'respond',
        'rewrite',
        'structure',
        'transform',
        'translate',
        'analyser',
        'arbitrer',
        'choisir',
        'clarifier',
        'composer',
        'decider',
        'diagnostiquer',
        'formuler',
        'prioriser',
        'produire',
        'reformuler',
        'repondre',
        'structurer',
        'transformer',
        'traduire',
    ];

    /**
     * @param array<string,mixed> $plan
     * @param array<string,mixed> $context
     */
    public function assertAcceptable(array $plan, array $context = []): void
    {
        $activityTypes = $this->stringList($plan['activity_types'] ?? null);

        $this->assertActivitySequence($plan, $activityTypes);
        $this->assertUsefulText($plan, 'pedagogical_goal', 24);
        $this->assertUsefulText($plan, 'business_context', 32);
        $this->assertPedagogicalGoalRequiresAction((string) $plan['pedagogical_goal']);
        $this->assertMasteryTargets($plan['mastery_targets'] ?? null);
        $this->assertEvidenceIds($plan, $context);
        $this->assertRules($plan, $context);
        $this->assertSourceAnchoring($plan, $context);
    }

    /**
     * @param array<string,mixed> $plan
     * @param array<int,string> $activityTypes
     */
    private function assertActivitySequence(array $plan, array $activityTypes): void
    {
        if (count($activityTypes) < 3) {
            throw new InvalidArgumentException('Pedagogical plan must contain at least three activity types.');
        }

        if (($activityTypes[array_key_last($activityTypes)] ?? null) !== self::FINAL_ASSESSMENT) {
            throw new InvalidArgumentException('Pedagogical plan must end with a final assessment.');
        }

        $beforeFinal = array_slice($activityTypes, 0, -1);
        if (in_array(self::FINAL_ASSESSMENT, $beforeFinal, true)) {
            throw new InvalidArgumentException('Pedagogical plan final assessment must appear only at the end.');
        }

        if (count(array_unique($activityTypes)) < 3) {
            throw new InvalidArgumentException('Pedagogical plan must include varied activity types.');
        }

        $coachType = (string) ($plan['coach_type'] ?? '');

        if ($coachType !== self::PROFESSIONAL_ENGLISH && in_array(self::TRANSLATION_DRILL, $activityTypes, true)) {
            throw new InvalidArgumentException('Pedagogical plan cannot use translation drills for this coach.');
        }

        $specificTypes = self::COACH_SPECIFIC_ACTIVITY_TYPES[$coachType] ?? [];
        if ($specificTypes !== [] && array_intersect($specificTypes, $activityTypes) === []) {
            throw new InvalidArgumentException('Pedagogical plan must include at least one coach-specific activity type.');
        }

        $onlySharedTypes = array_diff($activityTypes, self::SHARED_ACTIVITY_TYPES) === [];
        if ($onlySharedTypes && $specificTypes !== []) {
            throw new InvalidArgumentException('Pedagogical plan cannot rely only on shared generic activity types.');
        }
    }

    /**
     * @param array<string,mixed> $plan
     */
    private function assertUsefulText(array $plan, string $field, int $minLength): void
    {
        $value = trim((string) ($plan[$field] ?? ''));

        if (strlen($value) < $minLength) {
            throw new InvalidArgumentException(sprintf('Pedagogical plan %s is too vague.', $field));
        }

        if ($this->isGenericText($value)) {
            throw new InvalidArgumentException(sprintf('Pedagogical plan %s is too generic.', $field));
        }
    }

    private function assertPedagogicalGoalRequiresAction(string $goal): void
    {
        $text = $this->normalize($goal);

        foreach (self::ACTION_VERBS as $verb) {
            if (str_contains($text, $verb)) {
                return;
            }
        }

        throw new InvalidArgumentException('Pedagogical plan goal must require a concrete learner action.');
    }

    private function assertMasteryTargets(mixed $targets): void
    {
        if (!is_array($targets) || $targets === []) {
            throw new InvalidArgumentException('Pedagogical plan must include mastery targets.');
        }

        foreach ($targets as $target) {
            if (!is_array($target)) {
                throw new InvalidArgumentException('Pedagogical plan mastery targets must be objects.');
            }

            $label = trim((string) ($target['label'] ?? ''));
            if (strlen($label) < 8 || $this->isGenericText($label)) {
                throw new InvalidArgumentException('Pedagogical plan mastery target label is too generic.');
            }

            $criteria = $this->stringList($target['success_criteria'] ?? null);
            if (count($criteria) < 1) {
                throw new InvalidArgumentException('Pedagogical plan mastery targets need success criteria.');
            }

            foreach ($criteria as $criterion) {
                if (strlen($criterion) < 12 || $this->isGenericText($criterion)) {
                    throw new InvalidArgumentException('Pedagogical plan success criteria are too generic.');
                }
            }
        }
    }

    /**
     * @param array<string,mixed> $plan
     * @param array<string,mixed> $context
     */
    private function assertRules(array $plan, array $context): void
    {
        $rules = $this->stringList($plan['rules'] ?? null);

        if (count($rules) < 2) {
            throw new InvalidArgumentException('Pedagogical plan must include concrete generation rules.');
        }

        $sourceTokens = $this->sourceTokens($context, $plan);
        $sourceAwareRule = $sourceTokens === [];
        $evaluationRule = false;
        $usefulRules = 0;

        foreach ($rules as $rule) {
            $normalized = $this->normalize($rule);

            if (!$this->isGenericText($rule) && count($this->tokens($rule)) >= 3) {
                $usefulRules++;
            }

            if (
                str_contains($normalized, 'anchor')
                || str_contains($normalized, 'context')
                || str_contains($normalized, 'source')
                || str_contains($normalized, 'contexte')
                || str_contains($normalized, 'snippet')
                || count(array_intersect($sourceTokens, $this->tokens($rule))) > 0
            ) {
                $sourceAwareRule = true;
            }

            if (
                str_contains($normalized, 'reject')
                || str_contains($normalized, 'evaluate')
                || str_contains($normalized, 'rubric')
                || str_contains($normalized, 'criteria')
                || str_contains($normalized, 'score')
                || str_contains($normalized, 'action')
                || str_contains($normalized, 'corrige')
                || str_contains($normalized, 'evalue')
                || str_contains($normalized, 'rejette')
            ) {
                $evaluationRule = true;
            }
        }

        if ($usefulRules < 2) {
            throw new InvalidArgumentException('Pedagogical plan rules are too generic.');
        }

        if (!$sourceAwareRule) {
            throw new InvalidArgumentException('Pedagogical plan rules must anchor generation in authorized sources.');
        }

        if (!$evaluationRule) {
            throw new InvalidArgumentException('Pedagogical plan rules must define evaluation or rejection constraints.');
        }
    }

    /**
     * @param array<string,mixed> $plan
     * @param array<string,mixed> $context
     */
    private function assertSourceAnchoring(array $plan, array $context): void
    {
        $sourceTokens = $this->sourceTokens($context, $plan);

        if ($sourceTokens === []) {
            return;
        }

        $businessTokens = $this->tokens((string) ($plan['business_context'] ?? ''));
        if (array_intersect($sourceTokens, $businessTokens) === []) {
            throw new InvalidArgumentException('Pedagogical plan business context must cite authorized source evidence.');
        }

        $planTokens = $this->tokens(implode(' ', [
            (string) ($plan['pedagogical_goal'] ?? ''),
            (string) ($plan['business_context'] ?? ''),
            implode(' ', $this->stringList($plan['rules'] ?? null, true)),
            $this->masteryTargetText($plan['mastery_targets'] ?? []),
        ]));
        $minimumOverlap = count($sourceTokens) <= 4 ? 1 : 2;

        if (count(array_intersect($sourceTokens, $planTokens)) < $minimumOverlap) {
            throw new InvalidArgumentException('Pedagogical plan must be anchored in authorized source evidence.');
        }
    }

    /**
     * @param array<string,mixed> $plan
     * @param array<string,mixed> $context
     */
    private function assertEvidenceIds(array $plan, array $context): void
    {
        $available = $this->availableEvidenceIds($context);

        if ($available === []) {
            return;
        }

        $ids = $this->stringList($plan['evidence_ids'] ?? null);
        $availableLookup = array_fill_keys($available, true);

        foreach ($ids as $id) {
            if (!isset($availableLookup[$id])) {
                throw new InvalidArgumentException('Pedagogical plan cites unauthorized evidence.');
            }
        }

        $businessContext = (string) ($plan['business_context'] ?? '');
        foreach ($ids as $id) {
            if (str_contains($businessContext, $id)) {
                return;
            }
        }

        throw new InvalidArgumentException('Pedagogical plan business context must cite an authorized evidence id.');
    }

    /**
     * @param array<string,mixed> $context
     * @return list<string>
     */
    private function availableEvidenceIds(array $context): array
    {
        if (is_array($context['evidence_ids'] ?? null)) {
            return $this->stringList($context['evidence_ids'], true);
        }

        $ids = [];
        if (is_array($context['evidence'] ?? null)) {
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
     * @param array<string,mixed> $plan
     * @return array<int,string>
     */
    private function sourceTokens(array $context, array $plan): array
    {
        $snippets = $this->stringList(
            $context['source_snippets'] ?? $plan['source_snippets'] ?? [],
            true
        );

        return $this->tokens(implode(' ', $snippets));
    }

    private function isGenericText(string $value): bool
    {
        $normalized = $this->normalize($value);
        $tokens = $this->tokens($value);

        if (count($tokens) < 2) {
            return true;
        }

        foreach (self::GENERIC_PHRASES as $phrase) {
            if (str_contains($normalized, $phrase) && strlen($normalized) <= 90) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int,string>
     */
    private function stringList(mixed $values, bool $allowEmpty = false): array
    {
        if (!is_array($values)) {
            if ($allowEmpty) {
                return [];
            }

            throw new InvalidArgumentException('Pedagogical plan value must be an array of strings.');
        }

        $strings = [];
        foreach ($values as $value) {
            if (!is_string($value) || trim($value) === '') {
                if ($allowEmpty) {
                    continue;
                }

                throw new InvalidArgumentException('Pedagogical plan value must contain only strings.');
            }

            $strings[] = trim($value);
        }

        if (!$allowEmpty && $strings === []) {
            throw new InvalidArgumentException('Pedagogical plan value must not be empty.');
        }

        return array_values($strings);
    }

    /**
     * @return array<int,string>
     */
    private function tokens(string $value): array
    {
        preg_match_all('/[\p{L}\p{N}]{2,}/u', $value, $matches);
        $tokens = [];

        foreach ($matches[0] ?? [] as $rawToken) {
            $token = $this->normalize($rawToken);
            $isAcronym = strtoupper($rawToken) === $rawToken && strlen($rawToken) >= 2;

            if ((strlen($token) < 4 && !$isAcronym) || in_array($token, self::STOP_WORDS, true)) {
                continue;
            }

            $tokens[$token] = true;
        }

        return array_keys($tokens);
    }

    private function masteryTargetText(mixed $targets): string
    {
        if (!is_array($targets)) {
            return '';
        }

        $parts = [];
        foreach ($targets as $target) {
            if (!is_array($target)) {
                continue;
            }

            $parts[] = (string) ($target['label'] ?? '');
            if (is_array($target['success_criteria'] ?? null)) {
                $parts[] = implode(' ', array_filter(
                    $target['success_criteria'],
                    static fn(mixed $criterion): bool => is_string($criterion)
                ));
            }
        }

        return implode(' ', $parts);
    }

    private function normalize(string $value): string
    {
        $normalized = mb_strtolower(trim((string) preg_replace('/\s+/', ' ', $value)));

        return strtr($normalized, [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ã' => 'a', 'å' => 'a',
            'ç' => 'c',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'ñ' => 'n',
            'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'ý' => 'y', 'ÿ' => 'y',
        ]);
    }
}
