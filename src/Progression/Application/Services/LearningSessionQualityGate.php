<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use InvalidArgumentException;

class LearningSessionQualityGate
{
    private const STOP_WORDS = [
        'action',
        'avec',
        'dans',
        'des',
        'document',
        'each',
        'elle',
        'elles',
        'evidence',
        'pour',
        'project',
        'que',
        'qui',
        'sans',
        'source',
        'sur',
        'task',
        'the',
        'this',
        'une',
        'user',
        'vous',
        'with',
    ];

    /**
     * @param array<string,mixed> $session
     */
    public function assertAcceptable(array $session): void
    {
        $activities = $session['activities'] ?? null;

        if (!is_array($activities) || count($activities) < 3) {
            throw new InvalidArgumentException('A learning session must contain at least three activities.');
        }

        $this->assertSessionDiversity($activities);
        $sourceTokens = $this->sourceTokens($session);
        $allowedEvidenceIds = $this->evidenceIds($session);

        foreach ($activities as $activity) {
            if (!is_array($activity)) {
                throw new InvalidArgumentException('Learning activities must be objects.');
            }

            $this->assertActivity($session, $activity, $sourceTokens, $allowedEvidenceIds);
        }
    }

    /**
     * @param array<int,mixed> $activities
     */
    private function assertSessionDiversity(array $activities): void
    {
        $types = [];

        foreach ($activities as $activity) {
            if (!is_array($activity)) {
                continue;
            }

            $type = trim((string) ($activity['type'] ?? ''));

            if ($type !== '') {
                $types[] = $type;
            }
        }

        if (count(array_unique($types)) < 2) {
            throw new InvalidArgumentException('A learning session must include varied activity types.');
        }

        if (!in_array('final_assessment', $types, true)) {
            throw new InvalidArgumentException('A learning session must include a final assessment.');
        }

        if (($types[array_key_last($types)] ?? null) !== 'final_assessment') {
            throw new InvalidArgumentException('A learning session must end with a final assessment.');
        }

        $maxRepeat = (int) ceil(count($activities) / 2);

        foreach (array_count_values($types) as $count) {
            if ($count > $maxRepeat) {
                throw new InvalidArgumentException('A learning session repeats one activity type too often.');
            }
        }

        $this->assertInteractionDiversity($activities);
    }

    /**
     * @param array<int,mixed> $activities
     */
    private function assertInteractionDiversity(array $activities): void
    {
        $interactionTypes = [];

        foreach ($activities as $activity) {
            if (!is_array($activity)) {
                continue;
            }

            $interactionTypes[] = trim((string) ($activity['interaction_type'] ?? ''));
        }

        $distinct = array_unique(array_filter($interactionTypes));

        if ($distinct === [LearningInteractionContract::FREE_TEXT]) {
            throw new InvalidArgumentException('A learning session must not rely on free_text interactions only.');
        }

        if (count($distinct) < 2) {
            throw new InvalidArgumentException('A learning session must include at least two different interaction types.');
        }
    }

    /**
     * @param array<string,mixed> $session
     * @param array<string,mixed> $activity
     * @param array<int,string> $sourceTokens
     * @param list<string> $allowedEvidenceIds
     */
    private function assertActivity(
        array $session,
        array $activity,
        array $sourceTokens,
        array $allowedEvidenceIds
    ): void
    {
        $title = trim((string) ($activity['title'] ?? ''));
        $instruction = trim((string) ($activity['instruction'] ?? ''));
        $type = (string) ($activity['type'] ?? '');
        $payload = is_array($activity['payload'] ?? null) ? $activity['payload'] : [];
        $rubric = is_array($activity['hidden_rubric'] ?? null) ? $activity['hidden_rubric'] : [];
        $interactionType = trim((string) ($activity['interaction_type'] ?? ''));
        $interactionPayload = is_array($activity['interaction_payload'] ?? null) ? $activity['interaction_payload'] : [];

        if (strlen($title) < 4) {
            throw new InvalidArgumentException('Activity title is too weak.');
        }

        if (strlen($instruction) < 20) {
            throw new InvalidArgumentException('Activity instruction is too vague.');
        }

        if (!$this->instructionRequiresUserAction($instruction)) {
            throw new InvalidArgumentException('Activity instruction must require a user action.');
        }

        if ($payload === []) {
            throw new InvalidArgumentException('Activity payload must be contextualized.');
        }

        if (!$this->hasContextualPayload($payload)) {
            throw new InvalidArgumentException('Activity payload lacks a usable context or expected output.');
        }

        if (!$this->hasExpectedUserOutput($payload)) {
            throw new InvalidArgumentException('Activity payload lacks an expected user output.');
        }

        if ($interactionType === '') {
            throw new InvalidArgumentException('Activity must declare an interaction_type.');
        }

        if ($interactionPayload === []) {
            throw new InvalidArgumentException('Activity must declare a non-empty interaction_payload.');
        }

        LearningInteractionContract::validate($interactionType, $interactionPayload);

        $this->assertPayloadAnchoredToSources($instruction, $payload + ['interaction_payload' => $interactionPayload], $sourceTokens);
        $this->assertActivityEvidenceIds($payload, $allowedEvidenceIds);

        if ($rubric === [] || !is_array($rubric['criteria'] ?? null) || $rubric['criteria'] === []) {
            throw new InvalidArgumentException('Activity hidden rubric must contain criteria.');
        }

        if (!$this->hasUsefulRubricText($rubric, 'minimum_quality_bar')) {
            throw new InvalidArgumentException('Activity hidden rubric must contain a minimum quality bar.');
        }

        if (!$this->hasUsefulRejectRules($rubric)) {
            throw new InvalidArgumentException('Activity hidden rubric must contain reject rules.');
        }

        if ($type === 'translation_drill' && ($session['coach_type'] ?? '') !== 'professional_english') {
            throw new InvalidArgumentException('Translation drills are only acceptable for professional English sessions.');
        }
    }

    /**
     * @param array<string,mixed> $payload
     * @param list<string> $allowedEvidenceIds
     */
    private function assertActivityEvidenceIds(array $payload, array $allowedEvidenceIds): void
    {
        if ($allowedEvidenceIds === []) {
            return;
        }

        $ids = $payload['evidence_ids'] ?? null;
        if (!is_array($ids) || $ids === []) {
            throw new InvalidArgumentException('Activity payload must cite authorized evidence ids.');
        }

        $allowed = array_fill_keys($allowedEvidenceIds, true);
        foreach ($ids as $id) {
            if (!is_string($id) || !isset($allowed[$id])) {
                throw new InvalidArgumentException('Activity payload cites unauthorized evidence.');
            }
        }
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<int,string> $sourceTokens
     */
    private function assertPayloadAnchoredToSources(
        string $instruction,
        array $payload,
        array $sourceTokens
    ): void {
        if ($sourceTokens === []) {
            return;
        }

        $activityTokens = $this->tokens($instruction . ' ' . $this->payloadText($payload));
        $minimumOverlap = count($sourceTokens) <= 4 ? 1 : 2;

        if (count(array_intersect($sourceTokens, $activityTokens)) < $minimumOverlap) {
            throw new InvalidArgumentException('Activity payload must be anchored in authorized source evidence.');
        }
    }

    /**
     * @param array<string,mixed> $rubric
     */
    private function hasUsefulRubricText(array $rubric, string $key): bool
    {
        return is_string($rubric[$key] ?? null) && strlen(trim((string) $rubric[$key])) >= 12;
    }

    /**
     * @param array<string,mixed> $rubric
     */
    private function hasUsefulRejectRules(array $rubric): bool
    {
        $rejectIf = $rubric['reject_if'] ?? null;

        if (!is_array($rejectIf) || $rejectIf === []) {
            return false;
        }

        foreach ($rejectIf as $rule) {
            if (is_string($rule) && trim($rule) !== '') {
                return true;
            }
        }

        return false;
    }

    private function instructionRequiresUserAction(string $instruction): bool
    {
        $text = $this->normalizeFrench(mb_strtolower($instruction));
        $verbs = [
            'adapt',
            'analyze',
            'assemble',
            'answer',
            'build',
            'choose',
            'compare',
            'complete',
            'create',
            'describe',
            'draft',
            'explain',
            'formulate',
            'identify',
            'improve',
            'justify',
            'list',
            'memorize',
            'practice',
            'prioritize',
            'produce',
            'propose',
            'rank',
            'respond',
            'rewrite',
            'study',
            'submit',
            'transform',
            'translate',
            'write',
            'adaptez',
            'ameliorez',
            'analysez',
            'assemblez',
            'choisissez',
            'classez',
            'comparez',
            'completez',
            'construisez',
            'corrigez',
            'decrivez',
            'donnez',
            'ecrivez',
            'etudiez',
            'expliquez',
            'formulez',
            'identifiez',
            'jouez',
            'justifiez',
            'listez',
            'memorisez',
            'pratiquez',
            'preparez',
            'presentez',
            'priorisez',
            'produisez',
            'proposez',
            'redigez',
            'reformulez',
            'repondez',
            'simulez',
            'transformez',
            'traduisez',
        ];

        foreach ($verbs as $verb) {
            if (str_contains($text, $verb)) {
                return true;
            }
        }

        return false;
    }

    private function normalizeFrench(string $value): string
    {
        return strtr($value, [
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

    private function normalizeAccents(string $value): string
    {
        return strtr($value, [
            'à' => 'a', 'â' => 'a', 'ä' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i',
            'ô' => 'o', 'ö' => 'o',
            'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'ç' => 'c',
        ]);
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function hasContextualPayload(array $payload): bool
    {
        foreach (['situation', 'scenario', 'source', 'expected_output', 'options', 'message'] as $key) {
            $value = $payload[$key] ?? null;

            if (is_string($value) && strlen(trim($value)) >= 12) {
                return true;
            }

            if (is_array($value) && $value !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function hasExpectedUserOutput(array $payload): bool
    {
        foreach ([
            'expected_output',
            'question',
            'application_prompt',
            'source_text',
            'cloze_text',
            'items',
            'options',
            'incoming_message',
            'message',
            'questions',
            'decision_required',
            'success_bar',
            'objective',
            'goal',
            'steps',
            'front',
            'back',
            'objection',
            'intent',
            'ranking_criteria',
        ] as $key) {
            $value = $payload[$key] ?? null;

            if (is_string($value) && trim($value) !== '') {
                return true;
            }

            if (is_array($value) && $value !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string,mixed> $session
     * @return array<int,string>
     */
    private function sourceTokens(array $session): array
    {
        $snippets = [];
        $sources = $session['source_snippets'] ?? $session['prompt_payload']['source_snippets'] ?? [];

        if (!is_array($sources)) {
            return [];
        }

        foreach ($sources as $source) {
            if (is_string($source) && trim($source) !== '') {
                $snippets[] = $source;
            }
        }

        return $this->tokens(implode(' ', $snippets));
    }

    /**
     * @param array<string,mixed> $session
     * @return list<string>
     */
    private function evidenceIds(array $session): array
    {
        $ids = $session['evidence_ids'] ?? $session['prompt_payload']['evidence_ids'] ?? [];
        if (!is_array($ids)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            $ids,
            static fn(mixed $id): bool => is_string($id) && trim($id) !== ''
        )));
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function payloadText(array $payload): string
    {
        $parts = [];

        $payloadWithoutMetadata = $payload;
        unset($payloadWithoutMetadata['evidence_ids']);

        array_walk_recursive($payloadWithoutMetadata, static function (mixed $value) use (&$parts): void {
            if (is_string($value) && trim($value) !== '') {
                $parts[] = $value;
            }
        });

        return implode(' ', $parts);
    }

    /**
     * @return array<int,string>
     */
    private function tokens(string $value): array
    {
        preg_match_all('/[\p{L}\p{N}]{2,}/u', $value, $matches);
        $tokens = [];

        foreach ($matches[0] ?? [] as $rawToken) {
            $token = strtolower(trim($rawToken));
            $isAcronym = strtoupper($rawToken) === $rawToken && strlen($rawToken) >= 2;

            if ((strlen($token) < 4 && !$isAcronym) || in_array($token, self::STOP_WORDS, true)) {
                continue;
            }

            $tokens[$token] = true;
        }

        return array_keys($tokens);
    }
}
